<?php

namespace Tests\Feature\Api;

use App\Models\AudioChapter;
use App\Models\Entitlement;

class CatalogTest extends ApiTestCase
{
    public function test_catalog_filters_and_sorts(): void
    {
        $cheap = $this->book(['ebook' => [20000, 30000]], ['title' => 'ملت عشق', 'sales' => 10]);
        $dear = $this->book(['print' => 200000], ['title' => 'کلیدر', 'author' => 'محمود دولت‌آبادی', 'sales' => 50]);
        $this->book(['ebook' => 10000], ['title' => 'پیش‌نویس', 'status' => 'draft']);

        $this->getJson('/api/v1/catalog')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', (string) $dear->id) // popular first
            ->assertJsonStructure(['data', 'links', 'meta' => ['current_page', 'last_page', 'total']]);
        $this->getJson('/api/v1/catalog?sort=cheap')->assertJsonPath('data.0.id', (string) $cheap->id);
        $this->getJson('/api/v1/catalog?q=دولت')->assertJsonCount(1, 'data')->assertJsonPath('data.0.title', 'کلیدر');
        $this->getJson('/api/v1/catalog?fmt=print')->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/catalog?discount=1')->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.formats.0', ['key' => 'ebook', 'price' => 20000, 'oldPrice' => 30000, 'meta' => 'ebook']);
        $this->getJson('/api/v1/catalog?cat=novel')->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('data.0', ['id' => (string) $cheap->category_id, 'key' => 'novel', 'slug' => 'novel', 'name' => 'رمان', 'count' => 2]);
    }

    public function test_book_page_has_chapters_and_similar_books_but_no_secrets(): void
    {
        $book = $this->book(['ebook' => 30000, 'audio' => [48000, null, ['duration_sec' => 7200]]], ready: false);
        $book->formats->firstWhere('type', 'ebook')->forceFill(['file_path' => 'books/secret.enc.json', 'file_key' => 'SECRETKEY', 'sample_key' => 'SAMPLEKEY'])->save();
        $audio = $book->formats->firstWhere('type', 'audio');
        AudioChapter::create(['book_format_id' => $audio->id, 'sort' => 1, 'title' => 'فصل یکم', 'duration_sec' => 3000, 'file_path' => 'audio/1.mp3']);
        AudioChapter::create(['book_format_id' => $audio->id, 'sort' => 2, 'title' => 'فصل دوم', 'duration_sec' => 4200, 'file_path' => 'audio/2.mp3']);
        $other = $this->book(['print' => 90000]);

        $res = $this->getJson("/api/v1/books/{$book->id}")->assertOk()
            ->assertJsonPath('id', (string) $book->id)
            ->assertJsonPath('audioMinutes', 120)
            ->assertJsonPath('audioDuration', '۲ ساعت')
            ->assertJsonPath('chapters', [['n' => 1, 'title' => 'فصل یکم', 'sec' => 3000], ['n' => 2, 'title' => 'فصل دوم', 'sec' => 4200]])
            ->assertJsonPath('similar.0.id', (string) $other->id);
        foreach (['SECRETKEY', 'SAMPLEKEY', 'secret.enc.json', 'audio/1.mp3', 'file_key', 'file_path'] as $secret) {
            $this->assertStringNotContainsString($secret, $res->getContent());
        }
        $this->getJson('/api/v1/books/999999')->assertNotFound()->assertJson(['message' => 'موردی پیدا نشد.']);
    }

    public function test_library_progress_and_annotations(): void
    {
        $customer = $this->signIn($this->customer());
        $owned = $this->book(['ebook' => 30000]);
        $other = $this->book(['ebook' => 30000]);
        Entitlement::create(['customer_id' => $customer->id, 'book_id' => $owned->id, 'format' => 'ebook']);

        $this->postJson("/api/v1/progress/{$owned->id}", ['format' => 'ebook', 'page' => 12, 'pages' => 200, 'progress' => 6])
            ->assertOk()->assertJson(['bookId' => (string) $owned->id, 'format' => 'ebook', 'progress' => 6, 'page' => 12, 'pages' => 200]);
        $this->postJson("/api/v1/progress/{$other->id}", ['format' => 'ebook', 'progress' => 6])->assertForbidden();

        $this->getJson('/api/v1/library')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.progress', 6)->assertJsonPath('data.0.book.title', $owned->title);

        $items = [
            ['id' => 'a1', 'page' => 3, 'rects' => [[0.1, 0.2, 0.3, 0.02]], 'quote' => 'متن', 'color' => '#FCE38A'],
            ['id' => 'a2', 'page' => 5, 'rects' => [], 'note' => 'یادداشت'],
        ];
        $this->putJson("/api/v1/annotations/{$owned->id}", ['items' => $items])->assertOk()->assertJsonCount(2, 'data');
        $this->putJson("/api/v1/annotations/{$owned->id}", ['items' => [$items[1]]])->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/v1/annotations/{$owned->id}")->assertOk()->assertJsonPath('data.0.id', 'a2')->assertJsonPath('data.0.note', 'یادداشت');
        $this->putJson("/api/v1/annotations/{$other->id}", ['items' => $items])->assertForbidden();
    }

    public function test_coupon_validation_follows_the_apps_rules(): void
    {
        $this->signIn($this->customer());
        $lines = [['format' => 'ebook', 'amount' => 80000], ['format' => 'audio', 'amount' => 50000]];

        $this->postJson('/api/v1/cart/coupon', ['code' => 'hyper10', 'lines' => $lines])->assertOk()
            ->assertJsonPath('coupon.code', 'HYPER10')->assertJsonPath('coupon.percent', 10)->assertJsonPath('coupon.max', 50000)
            ->assertJsonPath('off', 13000);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'AUDIO20', 'lines' => $lines])->assertOk()->assertJsonPath('off', 10000);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'AUDIO20', 'lines' => [['format' => 'ebook', 'amount' => 80000]]])
            ->assertStatus(422)->assertJson(['message' => 'این کد فقط برای کتاب‌های صوتی است.']);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'WELCOME', 'lines' => [['format' => 'ebook', 'amount' => 80000]]])
            ->assertStatus(422)->assertJson(['message' => 'این کد برای خرید بالای ۱۰۰٬۰۰۰ تومان است.']);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'NOPE', 'lines' => $lines])->assertStatus(422)->assertJson(['message' => 'کد تخفیف معتبر نیست.']);
    }
}
