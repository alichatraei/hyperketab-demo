<?php

namespace App\Support\Pdf;

/**
 * Copies one page of a PDF into a PDF of its own, still vector: the page's content streams and every object
 * they use (fonts, images, forms, colour spaces …) are copied as stored, renumbered; links to other pages,
 * annotations, outlines and the rest of the document are left out.
 *
 * Each page file is laid out the same way, so PdfStamp can add the reader's watermark later by replacing
 * a single object:
 *   1 catalog · 2 page tree · 3 the page · 4 its resources · 5 "q" · 6 "Q q /HKwm0 Do Q" ·
 *   7 the watermark form /HKwm0 (empty here) · 8… the copied objects
 */
final class PdfPageExtractor
{
    public const PAGE_OBJ = 3;

    public const WATERMARK_OBJ = 7;

    public const WATERMARK_NAME = 'HKwm0';

    /** @var array<int, int> source object number → new number */
    private array $map = [];

    /** @var list<int> */
    private array $queue = [];

    private int $next = 8;

    public function __construct(private readonly PdfParser $pdf) {}

    public function count(): int
    {
        return count($this->pdf->pages());
    }

    /** Page $index (0-based) as a PDF file. */
    public function page(int $index): string
    {
        $pages = $this->pdf->pages();
        if (! isset($pages[$index])) {
            throw new PdfException("page {$index} does not exist");
        }
        [$page, $inherited] = $pages[$index];
        $this->map = [];
        $this->queue = [];
        $this->next = 8;

        $media = $this->box($inherited['MediaBox'] ?? null) ?? [0, 0, 595.28, 841.89];
        $crop = $this->box($inherited['CropBox'] ?? null);
        $rotate = $this->pdf->resolve($inherited['Rotate'] ?? null);
        $rotate = $rotate instanceof PdfRaw ? ((int) $rotate->number() % 360 + 360) % 360 : 0;

        $resources = $this->pdf->resolve($inherited['Resources'] ?? null);
        $resources = $resources instanceof PdfDict ? $resources->items : [];
        $newResources = [];
        foreach ($resources as $key => $value) {
            if ($key !== 'XObject') {
                $newResources[$key] = $this->copy($value);
            }
        }
        $xobjects = [];
        $xo = $this->pdf->resolve($resources['XObject'] ?? null);
        if ($xo instanceof PdfDict) {
            foreach ($xo->items as $key => $value) {
                $xobjects[$key] = $this->copy($value);
            }
        }
        $xobjects[self::WATERMARK_NAME] = new PdfRef(self::WATERMARK_OBJ);
        $newResources['XObject'] = new PdfDict($xobjects);

        $contents = [new PdfRef(5)];
        foreach ($this->contentRefs($page->get('Contents')) as $ref) {
            $contents[] = $this->copy($ref);
        }
        $contents[] = new PdfRef(6);

        $dict = [
            'Type' => new PdfName('Page'),
            'Parent' => new PdfRef(2),
            'MediaBox' => self::boxValue($media),
        ];
        if ($crop) {
            $dict['CropBox'] = self::boxValue($crop);
        }
        if ($rotate) {
            $dict['Rotate'] = new PdfRaw((string) $rotate);
        }
        foreach (['Group', 'UserUnit'] as $key) {
            if (($v = $page->get($key)) !== null) {
                $dict[$key] = $this->copy($v);
            }
        }
        $dict['Resources'] = new PdfRef(4);
        $dict['Contents'] = $contents;

        $copied = [];
        while ($this->queue) {
            $old = array_shift($this->queue);
            $copied[$this->map[$old]] = $this->body($this->pdf->object($old));
        }

        $objects = [
            1 => '<< /Type /Catalog /Pages 2 0 R >>',
            2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => self::serialize(new PdfDict($dict)),
            4 => self::serialize(new PdfDict($newResources)),
            5 => self::stream('', "q\n"),
            6 => self::stream('', "\nQ\nq /".self::WATERMARK_NAME." Do Q\n"),
            7 => self::stream('/Type /XObject /Subtype /Form /BBox '.self::serialize(self::boxValue($media)), ''),
        ] + $copied;

        return self::build($objects);
    }

    /** A copied value: references are renumbered (and queued); links to pages or the catalog become null. */
    private function copy(mixed $v): mixed
    {
        if ($v instanceof PdfRef) {
            if (isset($this->map[$v->num])) {
                return new PdfRef($this->map[$v->num]);
            }
            $target = $this->pdf->object($v->num);
            $dict = $target instanceof PdfStream ? $target->dict : $target;
            if ($target === null || ($dict instanceof PdfDict && in_array($dict->name('Type'), ['Page', 'Pages', 'Catalog'], true))) {
                return new PdfRaw('null');
            }
            $this->map[$v->num] = $this->next++;
            $this->queue[] = $v->num;

            return new PdfRef($this->map[$v->num]);
        }
        if ($v instanceof PdfDict) {
            return new PdfDict(array_map(fn ($x) => $this->copy($x), $v->items));
        }
        if (is_array($v)) {
            return array_map(fn ($x) => $this->copy($x), $v);
        }

        return $v;
    }

    private function body(mixed $object): string
    {
        if ($object instanceof PdfStream) {
            $items = $object->dict->items;
            unset($items['Length']); // written again for the copied data (an indirect /Length is not copied)
            $dict = substr(self::serialize($this->copy(new PdfDict($items))), 2, -2);

            return self::stream($dict, $object->data);
        }

        return self::serialize($this->copy($object));
    }

    /** @return list<PdfRef> */
    private function contentRefs(mixed $contents): array
    {
        if ($contents instanceof PdfRef) {
            $target = $this->pdf->object($contents->num);

            return is_array($target) ? array_values(array_filter($target, fn ($r) => $r instanceof PdfRef)) : ($target instanceof PdfStream ? [$contents] : []);
        }

        return is_array($contents) ? array_values(array_filter($contents, fn ($r) => $r instanceof PdfRef)) : [];
    }

    /** @return array{0:float,1:float,2:float,3:float}|null */
    private function box(mixed $v): ?array
    {
        $v = $this->pdf->resolve($v);
        if (! is_array($v) || count($v) < 4) {
            return null;
        }
        $n = array_map(fn ($x) => ($x = $this->pdf->resolve($x)) instanceof PdfRaw ? $x->number() : 0.0, array_slice($v, 0, 4));
        $box = [min($n[0], $n[2]), min($n[1], $n[3]), max($n[0], $n[2]), max($n[1], $n[3])];

        return $box[2] - $box[0] > 1 && $box[3] - $box[1] > 1 ? $box : null;
    }

    private static function boxValue(array $box): array
    {
        return array_map(fn ($n) => new PdfRaw(rtrim(rtrim(sprintf('%.4F', $n), '0'), '.') ?: '0'), $box);
    }

    public static function serialize(mixed $v): string
    {
        return match (true) {
            $v instanceof PdfName => '/'.$v->name,
            $v instanceof PdfRef => $v->num.' '.$v->gen.' R',
            $v instanceof PdfRaw => $v->raw,
            $v instanceof PdfDict => '<<'.implode('', array_map(fn ($k, $x) => ' /'.$k.' '.self::serialize($x), array_keys($v->items), $v->items)).' >>',
            is_array($v) => '['.implode(' ', array_map(fn ($x) => self::serialize($x), $v)).']',
            default => 'null',
        };
    }

    /** "<< $dict /Length n >> stream … endstream" */
    private static function stream(string $dict, string $data): string
    {
        return '<< '.trim($dict.' /Length '.strlen($data))." >>\nstream\n".$data."\nendstream";
    }

    /** @param array<int, string> $objects number → body */
    private static function build(array $objects): string
    {
        ksort($objects);
        $out = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $size = max(array_keys($objects)) + 1;
        $xref = strlen($out);
        $out .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $out .= isset($offsets[$i]) ? sprintf("%010d 00000 n \n", $offsets[$i]) : "0000000000 65535 f \n";
        }
        $id = bin2hex(random_bytes(16));

        return $out."trailer\n<< /Size {$size} /Root 1 0 R /ID [<{$id}> <{$id}>] >>\nstartxref\n{$xref}\n%%EOF\n";
    }
}
