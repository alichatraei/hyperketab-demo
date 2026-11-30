<?php

namespace Tests\Unit;

use App\Models\Book;
use App\Models\BookFormat;
use App\Services\ReaderCrypto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReaderCryptoTest extends TestCase
{
    use RefreshDatabase;

    public function test_encrypts_in_the_readers_format_and_round_trips(): void
    {
        Storage::fake('local');
        $book = Book::create(['title' => 'نمونه', 'slug' => 'sample', 'status' => 'published']);
        $f = BookFormat::create(['book_id' => $book->id, 'type' => 'ebook', 'price' => 30000]);
        $pdf = "%PDF-1.4\nhello";

        app(ReaderCrypto::class)->encryptBytes($f, $pdf);
        $f->refresh();

        $env = json_decode(Storage::disk('local')->get($f->file_path), true);
        $this->assertSame('AES-256-GCM', $env['alg']);
        $this->assertSame((string) $book->id, $env['aad']);
        $this->assertSame(12, strlen(base64_decode($env['iv'])));
        $this->assertStringNotContainsString('PDF', base64_decode($env['data']));
        $this->assertSame(32, strlen(base64_decode(app(ReaderCrypto::class)->key($f))));
        $this->assertSame($pdf, app(ReaderCrypto::class)->decrypt($f));
        $this->assertArrayNotHasKey('file_key', $f->toArray());
    }
}
