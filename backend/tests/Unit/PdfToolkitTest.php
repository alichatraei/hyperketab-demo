<?php

namespace Tests\Unit;

use App\Support\Pdf\PdfDict;
use App\Support\Pdf\PdfException;
use App\Support\Pdf\PdfPageExtractor;
use App\Support\Pdf\PdfParser;
use App\Support\Pdf\PdfRef;
use App\Support\Pdf\PdfStamp;
use App\Support\Pdf\PdfStream;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\PdfFixture;

/** Splitting PDFs into one-page PDFs and stamping them (the web reader's pages). */
class PdfToolkitTest extends TestCase
{
    public static function layouts(): array
    {
        return [
            'classic cross-reference table' => [PdfFixture::classic(), 'Page 1'],
            'object streams, PNG-predicted xref stream, incremental update' => [PdfFixture::objectStreams(), 'Page 1 updated'],
            'damaged cross-reference (rebuilt by scanning)' => [PdfFixture::brokenXref(), 'Page 1'],
        ];
    }

    #[DataProvider('layouts')]
    public function test_every_page_becomes_a_pdf_of_its_own(string $pdf, string $firstPageText): void
    {
        $pages = new PdfPageExtractor(new PdfParser($pdf));
        $this->assertSame(3, $pages->count());

        foreach ([1 => $firstPageText, 2 => 'Page 2', 3 => 'Page 3'] as $n => $text) {
            $page = $pages->page($n - 1);
            $this->assertStringStartsWith('%PDF-1.7', $page);
            $one = new PdfParser($page);
            $this->assertCount(1, $one->pages());
            [$dict] = $one->pages()[0];

            $this->assertStringContainsString("({$text}) Tj", $this->content($one, $dict));
            foreach (array_diff([1, 2, 3], [$n]) as $other) {
                $this->assertStringNotContainsString("(Page {$other})", $this->content($one, $dict));
            }
            // inherited from the page tree: media box and font
            $this->assertSame(['0', '0', '420', '595'], array_map(fn ($v) => $v->raw, $one->resolve($dict->get('MediaBox'))));
            $font = $one->resolve($one->resolve($one->resolve($dict->get('Resources'))->get('Font'))->get('F1'));
            $this->assertSame('Helvetica', $font->name('BaseFont'));
            // the link to page 2 is not carried along; page 2 keeps its rotation
            $this->assertNull($dict->get('Annots'));
            $this->assertSame($n === 2 ? '90' : null, $dict->get('Rotate')?->raw);
        }
    }

    public function test_password_protected_files_are_recognised(): void
    {
        $this->assertTrue((new PdfParser(PdfFixture::encrypted()))->isEncrypted());
        $this->assertFalse((new PdfParser(PdfFixture::classic()))->isEncrypted());
    }

    public function test_other_files_are_refused(): void
    {
        $this->expectException(PdfException::class);
        new PdfParser("PK\x03\x04 an epub");
    }

    public function test_the_stamp_is_added_to_the_page_and_the_page_is_kept(): void
    {
        $page = (new PdfPageExtractor(new PdfParser(PdfFixture::objectStreams())))->page(1);
        $stamped = PdfStamp::apply($page, 'HK-12 · 09121234567 · کیان', 'Personal copy · HK-12 · 09121234567 · Order HK-248192');

        $this->assertStringStartsWith($page, $stamped); // an incremental update: the page itself is untouched
        $pdf = new PdfParser($stamped);
        [$dict] = $pdf->pages()[0];
        $this->assertStringContainsString('(Page 2) Tj', $this->content($pdf, $dict));

        $xobjects = $pdf->resolve($pdf->resolve($dict->get('Resources'))->get('XObject'));
        $form = $pdf->object($xobjects->get(PdfPageExtractor::WATERMARK_NAME)->num);
        $this->assertInstanceOf(PdfStream::class, $form);
        $this->assertSame('Form', $form->dict->name('Subtype'));
        $text = $pdf->decode($form);
        $this->assertStringContainsString("(HK-12 \xB7 09121234567) Tj", $text); // Persian dropped, · in WinAnsi
        $this->assertStringContainsString("(Personal copy \xB7 HK-12 \xB7 09121234567 \xB7 Order HK-248192) Tj", $text);
        $this->assertStringContainsString('0 1 -1 0 420.00 0.00 cm', $text); // page 2 is shown turned: so is the stamp
        $font = $pdf->resolve($pdf->resolve($form->dict->get('Resources'))->get('Font'));
        $this->assertSame('Helvetica-Bold', $pdf->resolve($font->get('F1'))->name('BaseFont'));
    }

    private function content(PdfParser $pdf, PdfDict $page): string
    {
        $refs = $pdf->resolve($page->get('Contents'));
        $out = '';
        foreach (is_array($refs) ? $refs : [$page->get('Contents')] as $ref) {
            $stream = $ref instanceof PdfRef ? $pdf->object($ref->num) : null;
            if ($stream instanceof PdfStream) {
                $out .= $pdf->decode($stream);
            }
        }

        return $out;
    }
}
