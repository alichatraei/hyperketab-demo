<?php

namespace Tests\Feature\Panels;

use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\CreateBookFormat;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\EditBookFormat;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\User;
use App\Services\ReaderCrypto;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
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
}
