<?php

namespace Tests\Support;

/**
 * Small PDFs written by hand for the PDF toolkit tests. Every page shows "Page N" in Helvetica (font and MediaBox
 * inherited from the page tree); page 2 is rotated and page 1 has a link annotation that points at page 2.
 */
final class PdfFixture
{
    /** Classic cross-reference table. */
    public static function classic(int $pages = 3, string $trailerExtra = ''): string
    {
        $objects = self::objects($pages);
        $out = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $size = max(array_keys($objects)) + 1;
        $xref = strlen($out);
        $out .= "xref\n0 {$size}\n0000000000 65535 f \n";
        for ($i = 1; $i < $size; $i++) {
            $out .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }

        return $out."trailer\n<< /Size {$size} /Root 1 0 R {$trailerExtra} >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /** startxref points nowhere: readers rebuild the table by scanning for "N 0 obj". */
    public static function brokenXref(int $pages = 3): string
    {
        return preg_replace('/startxref\n\d+/', "startxref\n999999", self::classic($pages));
    }

    /** Password-protected (only the trailer's /Encrypt matters here). */
    public static function encrypted(): string
    {
        return self::classic(1, '/Encrypt << /Filter /Standard /V 1 /R 2 /O <00> /U <00> /P -4 >> /ID [<01> <01>]');
    }

    /**
     * PDF 1.5 layout: the dictionaries packed in an object stream, a cross-reference stream compressed with the PNG
     * "Up" predictor, and an incremental update on top that changes page 1's content.
     */
    public static function objectStreams(int $pages = 3): string
    {
        $objects = self::objects($pages);
        $packed = array_filter($objects, fn ($body) => ! str_contains($body, "\nstream\n"));
        $loose = array_diff_key($objects, $packed);

        $stmNum = max(array_keys($objects)) + 1;
        $xrefNum = $stmNum + 1;
        $head = $data = '';
        $index = [];
        foreach ($packed as $num => $body) {
            $index[$num] = count($index);
            $head .= $num.' '.strlen($data).' ';
            $data .= $body."\n";
        }
        $stm = gzcompress($head.$data);
        $loose[$stmNum] = '<< /Type /ObjStm /N '.count($packed).' /First '.strlen($head).' /Filter /FlateDecode /Length '.strlen($stm)." >>\nstream\n{$stm}\nendstream";

        $out = "%PDF-1.5\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        ksort($loose);
        foreach ($loose as $num => $body) {
            $offsets[$num] = strlen($out);
            $out .= "{$num} 0 obj\n{$body}\nendobj\n";
        }
        $offsets[$xrefNum] = strlen($out);
        $rows = [[0, 0, 65535]];
        for ($i = 1; $i <= $xrefNum; $i++) {
            $rows[] = isset($index[$i]) ? [2, $stmNum, $index[$i]] : [1, $offsets[$i], 0];
        }
        $out .= self::xrefStream($xrefNum, $rows, $xrefNum + 1, 0)."startxref\n{$offsets[$xrefNum]}\n%%EOF\n";

        // incremental update: page 1 gets new content
        $firstContent = 5;
        $newContent = gzcompress("BT /F1 24 Tf 72 500 Td (Page 1 updated) Tj ET\n");
        $offset = strlen($out);
        $out .= "{$firstContent} 0 obj\n<< /Filter /FlateDecode /Length ".strlen($newContent)." >>\nstream\n{$newContent}\nendstream\nendobj\n";
        $xref2 = strlen($out);
        $xref2Num = $xrefNum + 1;
        $out .= self::xrefStream($xref2Num, [[1, $offset, 0], [1, $xref2, 0]], $xref2Num + 1, $offsets[$xrefNum], [$firstContent, 1, $xref2Num, 1]);

        return $out."startxref\n{$xref2}\n%%EOF\n";
    }

    /** @return array<int, string> catalog 1, pages 2, font 3, then page/content pairs and the link annotation */
    private static function objects(int $pages): array
    {
        $kids = [];
        $objects = [];
        for ($i = 1; $i <= $pages; $i++) {
            $page = 2 + 2 * $i;
            $kids[] = "{$page} 0 R";
            $extra = match ($i) {
                1 => ' /Annots ['.(4 + 2 * $pages).' 0 R]',
                2 => ' /Rotate 90',
                default => '',
            };
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /Contents '.($page + 1)." 0 R{$extra} >>";
            $content = gzcompress("BT /F1 24 Tf 72 500 Td (Page {$i}) Tj ET\n");
            $objects[$page + 1] = '<< /Filter /FlateDecode /Length '.strlen($content).">>\nstream\n{$content}\nendstream";
        }
        $objects[4 + 2 * $pages] = '<< /Type /Annot /Subtype /Link /Rect [0 0 50 50] /Dest [6 0 R /Fit] >>';
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids)."] /Count {$pages} /MediaBox [0 0 420 595] /Resources << /Font << /F1 3 0 R >> >> >>";
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        ksort($objects);

        return $objects;
    }

    /** @param  list<array{int,int,int}>  $rows  W = [1 4 2], PNG Up predictor */
    private static function xrefStream(int $num, array $rows, int $size, int $prev, ?array $index = null): string
    {
        $raw = '';
        $previous = str_repeat("\0", 7);
        foreach ($rows as [$type, $a, $b]) {
            $row = chr($type).pack('N', $a).pack('n', $b);
            $raw .= "\x02";
            for ($i = 0; $i < 7; $i++) {
                $raw .= chr((ord($row[$i]) - ord($previous[$i]) + 256) % 256);
            }
            $previous = $row;
        }
        $data = gzcompress($raw);
        $dict = "/Type /XRef /Size {$size} /Root 1 0 R /W [1 4 2] /Filter /FlateDecode /DecodeParms << /Predictor 12 /Columns 7 >>"
            .($index ? ' /Index ['.implode(' ', $index).']' : '').($prev ? " /Prev {$prev}" : '');

        return "{$num} 0 obj\n<< {$dict} /Length ".strlen($data)." >>\nstream\n{$data}\nendstream\nendobj\n";
    }
}
