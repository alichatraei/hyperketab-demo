<?php

namespace App\Support\Pdf;

/**
 * Reads PDF values from a byte string: names, numbers, strings, arrays, dictionaries and "num gen R" references.
 * Strings and numbers keep their source text (PdfRaw) because the toolkit only copies them.
 */
final class PdfLexer
{
    private const WS = " \t\n\r\f\0";

    private const DELIM = '()<>[]{}/%';

    private int $len;

    public function __construct(public readonly string $s, public int $p = 0)
    {
        $this->len = strlen($s);
    }

    public function skipWs(): void
    {
        while ($this->p < $this->len) {
            $this->p += strspn($this->s, self::WS, $this->p);
            if ($this->p < $this->len && $this->s[$this->p] === '%') {
                $this->p += strcspn($this->s, "\r\n", $this->p);

                continue;
            }
            break;
        }
    }

    /** Is the next token this keyword (followed by whitespace, a delimiter or the end)? Does not move. */
    public function at(string $keyword): bool
    {
        $this->skipWs();
        if ($this->p + strlen($keyword) > $this->len || substr_compare($this->s, $keyword, $this->p, strlen($keyword)) !== 0) {
            return false;
        }
        $after = $this->s[$this->p + strlen($keyword)] ?? ' ';

        return str_contains(self::WS.self::DELIM, $after);
    }

    public function expect(string $keyword): void
    {
        if (! $this->at($keyword)) {
            throw new PdfException("expected '{$keyword}' at byte {$this->p}");
        }
        $this->p += strlen($keyword);
    }

    /** The next bare token (number or keyword) without parsing it. */
    public function token(): string
    {
        $this->skipWs();
        $n = strcspn($this->s, self::WS.self::DELIM, $this->p);
        $t = substr($this->s, $this->p, $n);
        $this->p += $n;

        return $t;
    }

    public function integer(): int
    {
        $t = $this->token();
        if (! preg_match('/^[+-]?\d+$/', $t)) {
            throw new PdfException("expected an integer at byte {$this->p}, found '".substr($t, 0, 20)."'");
        }

        return (int) $t;
    }

    public function value(int $depth = 0): mixed
    {
        if ($depth > 200) {
            throw new PdfException('nesting too deep');
        }
        $this->skipWs();
        if ($this->p >= $this->len) {
            throw new PdfException('unexpected end of data');
        }
        $c = $this->s[$this->p];

        if ($c === '/') {
            $this->p++;
            $n = strcspn($this->s, self::WS.self::DELIM, $this->p);
            $name = substr($this->s, $this->p, $n);
            $this->p += $n;

            return new PdfName($name);
        }
        if ($c === '<' && ($this->s[$this->p + 1] ?? '') === '<') {
            $this->p += 2;
            $items = [];
            while (true) {
                $this->skipWs();
                if ($this->p >= $this->len) {
                    throw new PdfException('unterminated dictionary');
                }
                if ($this->s[$this->p] === '>' && ($this->s[$this->p + 1] ?? '') === '>') {
                    $this->p += 2;

                    return new PdfDict($items);
                }
                $key = $this->value($depth + 1);
                if (! $key instanceof PdfName) {
                    throw new PdfException("dictionary key is not a name at byte {$this->p}");
                }
                $items[$key->name] = $this->value($depth + 1);
            }
        }
        if ($c === '<') {
            $end = strpos($this->s, '>', $this->p);
            if ($end === false) {
                throw new PdfException('unterminated hex string');
            }
            $raw = substr($this->s, $this->p, $end - $this->p + 1);
            $this->p = $end + 1;

            return new PdfRaw($raw);
        }
        if ($c === '[') {
            $this->p++;
            $items = [];
            while (true) {
                $this->skipWs();
                if ($this->p >= $this->len) {
                    throw new PdfException('unterminated array');
                }
                if ($this->s[$this->p] === ']') {
                    $this->p++;

                    return $items;
                }
                $items[] = $this->value($depth + 1);
            }
        }
        if ($c === '(') {
            $start = $this->p;
            $level = 0;
            for ($i = $this->p; $i < $this->len; $i++) {
                $ch = $this->s[$i];
                if ($ch === '\\') {
                    $i++;
                } elseif ($ch === '(') {
                    $level++;
                } elseif ($ch === ')' && --$level === 0) {
                    $this->p = $i + 1;

                    return new PdfRaw(substr($this->s, $start, $i - $start + 1));
                }
            }
            throw new PdfException('unterminated string');
        }

        $start = $this->p;
        $t = $this->token();
        if ($t === '') {
            throw new PdfException("unexpected '{$c}' at byte {$start}");
        }
        if (preg_match('/^\d+$/', $t)) {
            // "num gen R"?
            $after = $this->p;
            $gen = $this->token();
            if (preg_match('/^\d+$/', $gen) && $this->token() === 'R') {
                return new PdfRef((int) $t, (int) $gen);
            }
            $this->p = $after;

            return new PdfRaw($t);
        }
        if (is_numeric($t) || preg_match('/^[+-]?(\d+\.?\d*|\.\d+)$/', $t) || in_array($t, ['true', 'false', 'null'], true)) {
            return new PdfRaw($t);
        }
        $this->p = $start;
        throw new PdfException("unexpected keyword '".substr($t, 0, 20)."' at byte {$start}");
    }
}
