<?php

namespace App\Support\Pdf;

use Throwable;

/**
 * Reads the objects of a PDF file, enough to copy single pages out of it (PdfPageExtractor):
 * classic and stream cross-reference sections (with /Prev chains and hybrid /XRefStm files), object streams,
 * FlateDecode with PNG/TIFF predictors, and a rebuild by scanning for "N G obj" when the cross-reference data
 * is damaged. Password-protected (encrypted) files are reported by isEncrypted(); their content is not decrypted.
 */
final class PdfParser
{
    /** @var array<int, array{0:int,1:int,2:int}> object number → [1, offset, gen] | [2, object stream, index] | [0, 0, 0] free */
    private array $xref = [];

    /** @var array<int, int>|null object number → offset, found by scanning the file */
    private ?array $scanned = null;

    private PdfDict $trailer;

    /** @var array<int, mixed> */
    private array $objects = [];

    /** @var array<int, array{0:string,1:array<int,int>}> object stream → [decoded data, object number → offset] */
    private array $objectStreams = [];

    /** @var list<array{0:PdfDict,1:array<string,mixed>}>|null */
    private ?array $pages = null;

    public function __construct(private readonly string $data)
    {
        $head = substr($data, 0, 1024);
        if (! str_contains($head, '%PDF-')) {
            throw new PdfException('این فایل PDF نیست.');
        }
        try {
            $this->readCrossReferences();
        } catch (Throwable) {
            $this->rebuild();
        }
        if (! $this->trailer->get('Root') || ! $this->resolve($this->trailer->get('Root')) instanceof PdfDict) {
            $this->rebuild();
        }
    }

    public function trailer(): PdfDict
    {
        return $this->trailer;
    }

    public function isEncrypted(): bool
    {
        return $this->trailer->get('Encrypt') !== null;
    }

    /** Follows references to the object they point at (null when it does not exist). */
    public function resolve(mixed $v): mixed
    {
        for ($i = 0; $v instanceof PdfRef && $i < 32; $i++) {
            $v = $this->object($v->num);
        }

        return $v instanceof PdfRef ? null : $v;
    }

    public function object(int $num): mixed
    {
        if (array_key_exists($num, $this->objects)) {
            return $this->objects[$num];
        }
        $this->objects[$num] = null; // guards against reference loops while parsing
        $entry = $this->xref[$num] ?? null;
        try {
            $v = match ($entry[0] ?? 0) {
                1 => $this->indirectAt($entry[1], $num),
                2 => $this->fromObjectStream($entry[1], $num),
                default => null,
            };
        } catch (Throwable) {
            $offset = $this->scan()[$num] ?? null;
            try {
                $v = $offset !== null ? $this->indirectAt($offset, $num) : null;
            } catch (Throwable) {
                $v = null;
            }
        }

        return $this->objects[$num] = $v;
    }

    /**
     * Pages in reading order, each with the attributes it inherits from the page tree.
     *
     * @return list<array{0:PdfDict,1:array<string,mixed>}> [page dictionary, [Resources|MediaBox|CropBox|Rotate => value]]
     */
    public function pages(): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }
        $root = $this->resolve($this->trailer->get('Root'));
        $out = [];
        $this->walk($root instanceof PdfDict ? $root->get('Pages') : null, [], $out, [], 0);

        return $this->pages = $out;
    }

    /** Decoded data of a stream (FlateDecode / ASCIIHexDecode, with predictors). */
    public function decode(PdfStream $stream): string
    {
        $filters = $this->resolve($stream->dict->get('Filter'));
        $filters = $filters === null ? [] : (is_array($filters) ? $filters : [$filters]);
        $parms = $this->resolve($stream->dict->get('DecodeParms') ?? $stream->dict->get('DP'));
        $data = $stream->data;
        foreach (array_values($filters) as $i => $f) {
            $f = $this->resolve($f);
            $name = $f instanceof PdfName ? $f->name : '';
            $parm = $this->resolve(is_array($parms) ? ($parms[$i] ?? null) : $parms);
            $data = match ($name) {
                'FlateDecode', 'Fl' => self::predict(self::inflate($data), $parm instanceof PdfDict ? $parm : null, $this),
                'ASCIIHexDecode', 'AHx' => self::hex($data),
                default => throw new PdfException("unsupported filter /{$name}"),
            };
        }

        return $data;
    }

    /* ---------------- cross-reference sections ---------------- */

    private function readCrossReferences(): void
    {
        $pos = strrpos($this->data, 'startxref');
        if ($pos === false) {
            throw new PdfException('no startxref');
        }
        $offset = (new PdfLexer($this->data, $pos + 9))->integer();
        $seen = [];
        $trailer = null;
        while ($offset !== null && ! isset($seen[$offset]) && count($seen) < 500) {
            $seen[$offset] = true;
            [$dict, $offset] = $this->section($offset);
            $trailer ??= $dict;
        }
        if (! $trailer instanceof PdfDict) {
            throw new PdfException('no trailer');
        }
        $this->trailer = $trailer;
    }

    /** @return array{0:PdfDict,1:?int} [trailer dictionary, previous section offset] */
    private function section(int $offset): array
    {
        $lex = new PdfLexer($this->data, $offset);
        if ($lex->at('xref')) {
            $lex->expect('xref');
            while (! $lex->at('trailer')) {
                $start = $lex->integer();
                $count = $lex->integer();
                for ($i = 0; $i < $count; $i++) {
                    $lex->skipWs();
                    if (! preg_match('/\G(\d+)[ \t]+(\d+)[ \t]+([nf])/', $this->data, $m, 0, $lex->p)) {
                        throw new PdfException("bad xref entry at byte {$lex->p}");
                    }
                    $lex->p += strlen($m[0]);
                    $this->xref[$start + $i] ??= $m[3] === 'n' ? [1, (int) $m[1], (int) $m[2]] : [0, 0, 0];
                }
            }
            $lex->expect('trailer');
            $dict = $lex->value();
            if (! $dict instanceof PdfDict) {
                throw new PdfException('bad trailer');
            }
            if (($stm = $dict->get('XRefStm')) instanceof PdfRaw) {
                // hybrid file: the stream lists the objects kept in object streams
                $this->section((int) $stm->raw);
            }
        } else {
            $stream = $this->indirectAt($offset);
            if (! $stream instanceof PdfStream || $stream->dict->name('Type') !== 'XRef') {
                throw new PdfException('startxref does not point at a cross-reference section');
            }
            $this->xrefStream($stream);
            $dict = $stream->dict;
        }
        $prev = $dict->get('Prev');

        return [$dict, $prev instanceof PdfRaw ? (int) $prev->raw : null];
    }

    private function xrefStream(PdfStream $stream): void
    {
        $w = array_map(fn ($v) => (int) ($v instanceof PdfRaw ? $v->raw : 0), (array) ($stream->dict->get('W') ?? []));
        if (count($w) < 3) {
            throw new PdfException('bad /W in cross-reference stream');
        }
        $size = (int) (($stream->dict->get('Size') instanceof PdfRaw) ? $stream->dict->get('Size')->raw : 0);
        $index = array_map(fn ($v) => (int) ($v instanceof PdfRaw ? $v->raw : 0), (array) ($stream->dict->get('Index') ?? [new PdfRaw('0'), new PdfRaw((string) $size)]));
        $data = $this->decode($stream);
        $row = $w[0] + $w[1] + $w[2];
        $at = 0;
        for ($k = 0; $k + 1 < count($index); $k += 2) {
            for ($i = 0; $i < $index[$k + 1]; $i++, $at += $row) {
                if ($at + $row > strlen($data)) {
                    return;
                }
                $type = $w[0] ? self::uint($data, $at, $w[0]) : 1;
                $f2 = self::uint($data, $at + $w[0], $w[1]);
                $f3 = $w[2] ? self::uint($data, $at + $w[0] + $w[1], $w[2]) : 0;
                $this->xref[$index[$k] + $i] ??= match ($type) {
                    1 => [1, $f2, $f3],
                    2 => [2, $f2, $f3],
                    default => [0, 0, 0],
                };
            }
        }
    }

    private static function uint(string $s, int $at, int $n): int
    {
        $v = 0;
        for ($i = 0; $i < $n; $i++) {
            $v = ($v << 8) | ord($s[$at + $i]);
        }

        return $v;
    }

    /** Damaged cross-reference data: find every "N G obj" in the file (the last one of a number wins). */
    private function rebuild(): void
    {
        $this->xref = [];
        $this->objects = [];
        $this->objectStreams = [];
        foreach ($this->scan() as $num => $offset) {
            $this->xref[$num] = [1, $offset, 0];
        }
        // objects kept inside object streams
        foreach (array_keys($this->scan()) as $num) {
            try {
                $o = $this->object($num);
            } catch (Throwable) {
                continue;
            }
            if ($o instanceof PdfStream && $o->dict->name('Type') === 'ObjStm') {
                try {
                    foreach (array_keys($this->objectStream($num)[1]) as $inner) {
                        $this->xref[$inner] ??= [2, $num, 0];
                    }
                } catch (Throwable) {
                }
            }
        }
        $this->objects = [];
        $trailer = null;
        if (($t = strrpos($this->data, 'trailer')) !== false) {
            try {
                $lex = new PdfLexer($this->data, $t + 7);
                $trailer = $lex->value();
            } catch (Throwable) {
            }
        }
        if (! $trailer instanceof PdfDict || ! $this->resolve($trailer->get('Root')) instanceof PdfDict) {
            $trailer = null;
            foreach (array_keys($this->xref) as $num) {
                $o = $this->object($num);
                if ($o instanceof PdfDict && $o->name('Type') === 'Catalog') {
                    $trailer = new PdfDict(['Root' => new PdfRef($num)]);
                    break;
                }
            }
        }
        if (! $trailer) {
            throw new PdfException('فایل PDF آسیب دیده است و خوانده نشد.');
        }
        $this->trailer = $trailer;
    }

    /** @return array<int, int> */
    private function scan(): array
    {
        if ($this->scanned === null) {
            $this->scanned = [];
            preg_match_all('/(?<![0-9])(\d{1,10})[ \t\r\n]+(\d{1,5})[ \t\r\n]+obj\b/', $this->data, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[1] as $i => [$num, $offset]) {
                $this->scanned[(int) $num] = $offset;
            }
        }

        return $this->scanned;
    }

    /* ---------------- objects ---------------- */

    /** "num gen obj value [stream … endstream] endobj" at a byte offset; checks the number when one is expected. */
    private function indirectAt(int $offset, ?int $expect = null): mixed
    {
        $lex = new PdfLexer($this->data, $offset);
        $num = $lex->integer();
        $lex->integer();
        $lex->expect('obj');
        if ($expect !== null && $num !== $expect) {
            throw new PdfException("object {$expect} is not at byte {$offset}");
        }
        $value = $lex->value();
        if ($value instanceof PdfDict && $lex->at('stream')) {
            $lex->expect('stream');
            $p = $lex->p;
            if (($this->data[$p] ?? '') === "\r") {
                $p++;
            }
            if (($this->data[$p] ?? '') === "\n") {
                $p++;
            }
            $len = $this->resolve($value->get('Length'));
            $len = $len instanceof PdfRaw ? (int) $len->raw : -1;
            if ($len < 0 || ! $this->endsStreamAt($p + $len)) {
                $end = strpos($this->data, 'endstream', $p);
                if ($end === false) {
                    throw new PdfException('unterminated stream');
                }
                $len = $end - $p;
                if ($len > 0 && $this->data[$p + $len - 1] === "\n") {
                    $len--;
                }
                if ($len > 0 && $this->data[$p + $len - 1] === "\r") {
                    $len--;
                }
            }

            return new PdfStream($value, substr($this->data, $p, $len));
        }

        return $value;
    }

    private function endsStreamAt(int $p): bool
    {
        if ($p > strlen($this->data)) {
            return false;
        }
        $p += strspn($this->data, "\r\n \t", $p);

        return $p + 9 <= strlen($this->data) && substr_compare($this->data, 'endstream', $p, 9) === 0;
    }

    private function fromObjectStream(int $stream, int $num): mixed
    {
        [$data, $offsets] = $this->objectStream($stream);
        if (! isset($offsets[$num])) {
            throw new PdfException("object {$num} is not in object stream {$stream}");
        }

        return (new PdfLexer($data, $offsets[$num]))->value();
    }

    /** @return array{0:string,1:array<int,int>} */
    private function objectStream(int $num): array
    {
        if (isset($this->objectStreams[$num])) {
            return $this->objectStreams[$num];
        }
        $stream = $this->object($num);
        if (! $stream instanceof PdfStream) {
            throw new PdfException("object stream {$num} is missing");
        }
        $data = $this->decode($stream);
        $n = (int) (($stream->dict->get('N') instanceof PdfRaw) ? $stream->dict->get('N')->raw : 0);
        $first = (int) (($stream->dict->get('First') instanceof PdfRaw) ? $stream->dict->get('First')->raw : 0);
        $lex = new PdfLexer($data);
        $offsets = [];
        for ($i = 0; $i < $n; $i++) {
            $obj = $lex->integer();
            $offsets[$obj] = $first + $lex->integer();
        }

        return $this->objectStreams[$num] = [$data, $offsets];
    }

    /** @param array<int, true> $seen */
    private function walk(mixed $node, array $inherited, array &$out, array $seen, int $depth): void
    {
        if ($node instanceof PdfRef) {
            if (isset($seen[$node->num])) {
                return;
            }
            $seen[$node->num] = true;
        }
        $node = $this->resolve($node);
        if (! $node instanceof PdfDict || $depth > 64) {
            return;
        }
        foreach (['Resources', 'MediaBox', 'CropBox', 'Rotate'] as $k) {
            if (($v = $node->get($k)) !== null) {
                $inherited[$k] = $v;
            }
        }
        $kids = $this->resolve($node->get('Kids'));
        if (is_array($kids) && $node->name('Type') !== 'Page') {
            foreach ($kids as $kid) {
                $this->walk($kid, $inherited, $out, $seen, $depth + 1);
            }

            return;
        }
        $out[] = [$node, $inherited];
    }

    /* ---------------- filters ---------------- */

    private static function inflate(string $data): string
    {
        $out = @gzuncompress($data);
        if ($out === false) {
            $out = @gzinflate(substr($data, 2));
        }
        if ($out === false) {
            // a damaged end (bad checksum, cut off): keep what inflates
            $ctx = @inflate_init(ZLIB_ENCODING_RAW);
            $out = $ctx ? @inflate_add($ctx, substr($data, 2), ZLIB_SYNC_FLUSH) : false;
        }
        if ($out === false) {
            throw new PdfException('compressed data could not be read');
        }

        return $out;
    }

    private static function hex(string $data): string
    {
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', explode('>', $data, 2)[0]);

        return (string) hex2bin(strlen($hex) % 2 ? $hex.'0' : $hex);
    }

    private static function predict(string $data, ?PdfDict $parm, self $doc): string
    {
        $int = fn (string $k, int $d) => ($v = $doc->resolve($parm?->get($k))) instanceof PdfRaw ? (int) $v->raw : $d;
        $predictor = $int('Predictor', 1);
        if ($predictor < 2) {
            return $data;
        }
        $colors = max(1, $int('Colors', 1));
        $bpc = max(1, $int('BitsPerComponent', 8));
        $columns = max(1, $int('Columns', 1));
        $bpp = max(1, intdiv($colors * $bpc, 8));
        $rowLen = intdiv($colors * $bpc * $columns + 7, 8);

        if ($predictor === 2) {
            if ($bpc !== 8) {
                return $data;
            }
            $out = '';
            foreach (str_split($data, $rowLen) as $row) {
                for ($i = $bpp; $i < strlen($row); $i++) {
                    $row[$i] = chr((ord($row[$i]) + ord($row[$i - $bpp])) & 0xFF);
                }
                $out .= $row;
            }

            return $out;
        }

        // PNG predictors: every row starts with its filter type
        $out = '';
        $prev = str_repeat("\0", $rowLen);
        for ($at = 0; $at + 1 <= strlen($data); $at += $rowLen + 1) {
            $type = ord($data[$at]);
            $row = substr($data, $at + 1, $rowLen);
            if (strlen($row) < $rowLen) {
                $row = str_pad($row, $rowLen, "\0");
            }
            for ($i = 0; $i < $rowLen; $i++) {
                $left = $i >= $bpp ? ord($row[$i - $bpp]) : 0;
                $up = ord($prev[$i]);
                $upLeft = $i >= $bpp ? ord($prev[$i - $bpp]) : 0;
                $x = ord($row[$i]);
                $v = match ($type) {
                    1 => $x + $left,
                    2 => $x + $up,
                    3 => $x + intdiv($left + $up, 2),
                    4 => $x + self::paeth($left, $up, $upLeft),
                    default => $x,
                };
                $row[$i] = chr($v & 0xFF);
            }
            $out .= $row;
            $prev = $row;
        }

        return $out;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);

        return $pa <= $pb && $pa <= $pc ? $a : ($pb <= $pc ? $b : $c);
    }
}
