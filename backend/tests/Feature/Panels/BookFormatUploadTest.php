<?php

namespace Tests\Feature\Panels;

use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\CreateBookFormat;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\EditBookFormat;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Schemas\BookFormatForm;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\User;
use App\Services\ReaderCrypto;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\PdfFixture;
use Tests\TestCase;

/** Ebook uploads from the content panel: only the encrypted envelope is kept, the plain temp file is deleted. */
class BookFormatUploadTest extends TestCase
{
    use RefreshDatabase;

    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');   // reader disk + Livewire temporary uploads
        $this->actingAs(User::factory()->content()->create());
        Filament::setCurrentPanel('content');
        $this->book = Book::create(['title' => 'بوف کور', 'slug' => 'بوف-کور', 'status' => 'draft']);
    }

    private function pdf(string $name, string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n{$body}\n%%EOF\n");
    }

    public function test_ebook_and_sample_are_encrypted_and_temp_files_removed(): void
    {
        $plain = "%PDF-1.4\nthe whole book\n%%EOF\n";

        Livewire::test(CreateBookFormat::class, ['parentRecord' => $this->book])
            ->fillForm([
                'type' => 'ebook',
                'price' => 85000,
                'is_active' => true,
                'allow_text_mode' => false,
                'ebook_upload' => $this->pdf('book.pdf', 'the whole book'),
                'sample_upload' => $this->pdf('sample.pdf', 'first pages'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $format = BookFormat::where('book_id', $this->book->id)->where('type', 'ebook')->firstOrFail();
        $this->assertSame('books/'.$this->book->id.'.enc.json', $format->file_path);
        $this->assertSame('pdf', $format->file_kind);
        $this->assertSame(strlen($plain), (int) $format->file_size);
        $this->assertNotNull($format->sample_path);
        $this->assertFalse($format->allow_text_mode);

        $disk = Storage::disk(config('hyperketab.reader.disk'));
        $this->assertStringNotContainsString('the whole book', $disk->get($format->file_path));
        $this->assertSame($plain, app(ReaderCrypto::class)->decrypt($format));

        // nothing but the two envelopes is left on the disk (no plain PDF, no Livewire temp file)
        $this->assertEqualsCanonicalizing(
            ['books/'.$this->book->id.'.enc.json', 'books/'.$this->book->id.'.sample.enc.json'],
            $disk->allFiles(),
        );
    }

    public function test_a_book_cannot_have_two_formats_of_the_same_type(): void
    {
        BookFormat::create(['book_id' => $this->book->id, 'type' => 'print', 'price' => 100000]);

        Livewire::test(CreateBookFormat::class, ['parentRecord' => $this->book])
            ->fillForm(['type' => 'print', 'price' => 120000])
            ->call('create')
            ->assertHasFormErrors(['type']);
    }

    public function test_replacing_the_file_on_the_edit_page(): void
    {
        $format = BookFormat::create(['book_id' => $this->book->id, 'type' => 'ebook', 'price' => 50000]);

        Livewire::test(EditBookFormat::class, ['record' => $format->getRouteKey(), 'parentRecord' => $this->book])
            ->assertSee('هنوز فایلی بارگذاری نشده است')
            ->fillForm(['ebook_upload' => $this->pdf('v2.pdf', 'second edition')])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSee('فایل رمزنگاری شد');

        $this->assertStringContainsString('second edition', app(ReaderCrypto::class)->decrypt($format->fresh()));
    }

    public function test_a_pdf_upload_builds_the_web_readers_pages(): void
    {
        $format = BookFormat::create(['book_id' => $this->book->id, 'type' => 'ebook', 'price' => 50000]);

        Livewire::test(EditBookFormat::class, ['record' => $format->getRouteKey(), 'parentRecord' => $this->book])
            ->fillForm([
                'ebook_upload' => UploadedFile::fake()->createWithContent('book.pdf', PdfFixture::classic(3)),
                'sample_upload' => UploadedFile::fake()->createWithContent('sample.pdf', PdfFixture::classic(1)),
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('نسخه وب آماده شد');

        $format->refresh();
        $this->assertSame('ready', $format->pages_status);
        $this->assertSame([3, 1], [$format->pages['full']['count'], $format->pages['sample']['count']]);
        $this->assertSame('آماده · ۳ صفحه · نمونه ۱ صفحه', BookFormatForm::webStatus($format));
        $this->assertCount(4, Storage::disk('local')->allFiles('pages'));

        // a file the toolkit cannot read: the app still gets it, the admin is told the web edition is missing
        Livewire::test(EditBookFormat::class, ['record' => $format->getRouteKey(), 'parentRecord' => $this->book])
            ->fillForm(['ebook_upload' => $this->pdf('broken.pdf', 'not really a pdf')])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('نسخه وب ساخته نشد');
        $this->assertSame('failed', $format->fresh()->pages_status);
    }

    public function test_audio_sample_is_stored_privately_and_replaced(): void
    {
        Livewire::test(CreateBookFormat::class, ['parentRecord' => $this->book])
            ->fillForm([
                'type' => 'audio',
                'price' => 60000,
                'is_active' => true,
                'sample_sec' => 95,
                'audio_sample_upload' => UploadedFile::fake()->createWithContent('نمونه.mp3', 'ID3 first sample'),
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $format = BookFormat::where('book_id', $this->book->id)->where('type', 'audio')->firstOrFail();
        $disk = Storage::disk(config('hyperketab.reader.disk'));
        $this->assertSame('audio/'.$this->book->id.'/sample.mp3', $format->sample_path);
        $this->assertNull($format->sample_key);
        $this->assertSame(95, (int) $format->sample_sec);
        $this->assertSame('ID3 first sample', $disk->get($format->sample_path));

        Livewire::test(EditBookFormat::class, ['record' => $format->getRouteKey(), 'parentRecord' => $this->book])
            ->assertSee('نمونه صوتی بارگذاری شد')
            ->fillForm(['audio_sample_upload' => UploadedFile::fake()->createWithContent('sample.m4a', 'new sample')])
            ->call('save')
            ->assertHasNoFormErrors();

        $format->refresh();
        $this->assertSame('audio/'.$this->book->id.'/sample.m4a', $format->sample_path);
        $this->assertSame('new sample', $disk->get($format->sample_path));
        // the old file is gone and no Livewire temp file is left behind
        $this->assertSame(['audio/'.$this->book->id.'/sample.m4a'], $disk->allFiles());

        Livewire::test(EditBookFormat::class, ['record' => $format->getRouteKey(), 'parentRecord' => $this->book])
            ->fillForm(['audio_sample_upload' => UploadedFile::fake()->createWithContent('notes.pdf', '%PDF-1.4')])
            ->call('save')
            ->assertHasFormErrors(['audio_sample_upload']);
    }
}
