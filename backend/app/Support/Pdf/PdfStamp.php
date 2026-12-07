<?php

namespace App\Support\Pdf;

/**
 * Stamps a page made by PdfPageExtractor with its reader's details, in the PDF itself: an incremental update
 * replaces the empty watermark form (object 7) with one that repeats $tile diagonally across the page and
 * prints $footer along the bottom edge. Text is Latin (Helvetica, no embedded font); anything else is dropped.
 */
final class PdfStamp
{
    public static function apply(string $page, string $tile, string $footer): string
    {
        $pdf = new PdfParser($page);
        $dict = $pdf->object(PdfPageExtractor::PAGE_OBJ);
        $dict = $dict instanceof PdfDict ? $dict : new PdfDict([]);
        $box = self::box($pdf, $dict->get('MediaBox')) ?? [0, 0, 595.28, 841.89];
        $visible = self::box($pdf, $dict->get('CropBox')) ?? $box;
        $rotate = $pdf->resolve($dict->get('Rotate'));
        $rotate = $rotate instanceof PdfRaw ? ((int) $rotate->number() % 360 + 360) % 360 : 0;

        $content = gzcompress(self::content($visible, $rotate, self::latin($tile), self::latin($footer)), 6);
        $size = $pdf->trailer()->get('Size');
        $size = $size instanceof PdfRaw ? (int) $size->raw : PdfPageExtractor::WATERMARK_OBJ + 1;
        preg_match_all('/startxref\s+(\d+)/', $page, $m);
        $prev = (int) end($m[1]);

        // the form (object 7, replaced) plus its font and transparency states as new objects after the last one
        $font = $size;
        $states = $size + 1;
        $base = rtrim($page, "\r\n")."\n";
        $bbox = PdfPageExtractor::serialize(array_map(fn ($v) => new PdfRaw(sprintf('%.2F', $v)), $box));
        $objects = [
            PdfPageExtractor::WATERMARK_OBJ => "<< /Type /XObject /Subtype /Form /BBox {$bbox} /Resources << /Font << /F1 {$font} 0 R >> /ExtGState {$states} 0 R >>"
                .' /Filter /FlateDecode /Length '.strlen($content)." >>\nstream\n{$content}\nendstream",
            $font => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>',
            $states => '<< /G1 << /Type /ExtGState /ca 0.1 >> /G2 << /Type /ExtGState /ca 0.55 >> >>',
        ];
        $body = '';
        $offsets = [];
        foreach ($objects as $num => $object) {
            $offsets[$num] = strlen($base) + strlen($body);
            $body .= "{$num} 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($base) + strlen($body);
        $table = "xref\n".PdfPageExtractor::WATERMARK_OBJ." 1\n".sprintf("%010d 00000 n \n", $offsets[PdfPageExtractor::WATERMARK_OBJ])
            ."{$font} 2\n".sprintf("%010d 00000 n \n%010d 00000 n \n", $offsets[$font], $offsets[$states]);

        return $base.$body.$table
            .'trailer'."\n<< /Size ".($size + 2)." /Root 1 0 R /Prev {$prev} >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /** @return array{0:float,1:float,2:float,3:float}|null */
    private static function box(PdfParser $pdf, mixed $v): ?array
    {
        $v = $pdf->resolve($v);
        if (! is_array($v) || count($v) !== 4) {
            return null;
        }
        $n = array_map(fn ($x) => ($x = $pdf->resolve($x)) instanceof PdfRaw ? $x->number() : 0.0, $v);

        return [min($n[0], $n[2]), min($n[1], $n[3]), max($n[0], $n[2]), max($n[1], $n[3])];
    }

    /**
     * Content of the watermark form. It is drawn in the page as it is shown: within the visible box (CropBox) and
     * turned with /Rotate, so the footer runs along the bottom edge the reader sees.
     */
    private static function content(array $box, int $rotate, string $tile, string $footer): string
    {
        [$x0, $y0, $x1, $y1] = $box;
        // shown upright: origin at the shown bottom-left corner, axes turned by the page's rotation
        [$cos, $sin, $ox, $oy] = match ($rotate) {
            90 => [0, 1, $x1, $y0],
            180 => [-1, 0, $x1, $y1],
            270 => [0, -1, $x0, $y1],
            default => [1, 0, $x0, $y0],
        };
        [$w, $h] = $rotate === 90 || $rotate === 270 ? [$y1 - $y0, $x1 - $x0] : [$x1 - $x0, $y1 - $y0];
        $cx = $w / 2;
        $cy = $h / 2;

        $fs = max(8.0, min(14.0, $w / 42));
        $stepX = self::width($tile) * $fs + 4 * $fs;
        $stepY = 5 * $fs;
        $c = cos(deg2rad(28));
        $s = sin(deg2rad(28));
        $r = hypot($w, $h) / 2 + $stepX;
        $text = self::escape($tile);

        $out = sprintf("q %d %d %d %d %.2F %.2F cm\n", $cos, $sin, -$sin, $cos, $ox, $oy);
        $out .= sprintf("q /G1 gs 0.12 0.12 0.15 rg BT /F1 %.2F Tf\n", $fs);
        for ($y = -$r, $row = 0; $y <= $r; $y += $stepY, $row++) {
            for ($x = -$r - ($row % 2) * $stepX / 2; $x <= $r; $x += $stepX) {
                $out .= sprintf("%.4F %.4F %.4F %.4F %.2F %.2F Tm (%s) Tj\n", $c, $s, -$s, $c, $cx + $x * $c - $y * $s, $cy + $x * $s + $y * $c, $text);
            }
        }
        $out .= "ET Q\n";

        $ffs = max(5.5, min(8.0, $w / 80));
        $out .= sprintf(
            "q /G2 gs 0.2 0.2 0.24 rg BT /F1 %.2F Tf %.2F %.2F Td (%s) Tj ET Q\n",
            $ffs, $cx - self::width($footer) * $ffs / 2, 2.4 * $ffs, self::escape($footer),
        );

        return $out."Q\n";
    }

    /** Approximate width of Helvetica-Bold text, in ems. */
    private static function width(string $text): float
    {
        $w = 0.0;
        foreach (str_split($text) as $ch) {
            $w += match (true) {
                $ch === ' ', $ch === "\xB7", $ch === '.', $ch === ':' => 0.28,
                ctype_digit($ch) => 0.556,
                ctype_upper($ch) => 0.72,
                default => 0.6,
            };
        }

        return $w;
    }

    /** WinAnsi text: ASCII and the middle dot; everything else is dropped, and so are the parts left empty by that. */
    private static function latin(string $text): string
    {
        $text = preg_replace('/[^\x20-\x7E·]/u', '', $text) ?? '';
        $parts = array_filter(array_map(fn ($p) => preg_replace('/\s+/', ' ', trim($p)), explode('·', $text)), fn ($p) => $p !== '');

        return implode(" \xB7 ", $parts);
    }

    private static function escape(string $text): string
    {
        return strtr($text, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }
}
