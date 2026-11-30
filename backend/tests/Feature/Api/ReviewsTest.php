<?php

namespace Tests\Feature\Api;

use App\Models\Book;
use App\Models\Customer;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\Review;
use App\Services\ReviewService;
use Database\Seeders\Dev\WordPressSchema;

class ReviewsTest extends ApiTestCase
{
    /** Headers of a fresh request: with that customer's bearer token, or a guest. */
    private function as(?Customer $customer): array
    {
        $this->app['auth']->forgetGuards();

        return $customer ? ['Authorization' => 'Bearer '.$customer->createToken('app')->plainTextToken] : [];
    }

    private function buyer(Book $book, string $phone = '09121111111', string $name = 'سارا محمدی'): Customer
    {
        $customer = $this->customer($phone);
        $customer->update(['name' => $name]);
        Entitlement::create(['customer_id' => $customer->id, 'book_id' => $book->id, 'format' => 'ebook']);

        return $customer;
    }

    private function websiteReview(int $productId, string $author, int $stars, string $text, string $ago, array $attrs = []): int
    {
        return WordPressSchema::review($this->wp(), $productId, $author, $stars, $text, $attrs + ['comment_date_gmt' => now('UTC')->sub($ago)->format('Y-m-d H:i:s')]);
    }

    public function test_public_list_merges_app_and_website_reviews_newest_first(): void
    {
        $this->freezeSecond();
        $book = $this->book(['ebook' => 30000, 'print' => 90000], ['wc_product_id' => 4100]);
        $narges = $this->wpUser(['display_name' => 'narges@example.com'], ['first_name' => 'نرگس', 'last_name' => 'طاهری']);
        $w1 = $this->websiteReview(4100, 'علی رضایی', 4, 'ترجمه روان و خوش‌خوانی دارد.', '2 days');
        $w2 = $this->websiteReview(4100, 'narges@example.com', 5, '<p>عالی &amp; خواندنی</p>', '5 days', ['user_id' => $narges, 'comment_author_email' => 'narges@example.com']);
        $this->websiteReview(4100, 'منتظر تأیید', 1, 'هنوز تأیید نشده', '1 hour', ['comment_approved' => '0']);
        $this->websiteReview(4100, 'مدیر سایت', 5, 'پاسخ مدیر به نظر', '1 day', ['comment_parent' => $w1]); // a reply
        $this->websiteReview(4100, 'یک نظر معمولی', 5, 'دیدگاه نوشته، نه نقد محصول', '1 day', ['comment_type' => 'comment']);
        $this->websiteReview(4200, 'کتاب دیگر', 1, 'برای محصول دیگری است', '1 day');
        $unrated = $this->websiteReview(4100, 'بی‌ستاره', 5, 'نظر بدون امتیاز', '1 day');
        $this->wp()->table('wp_commentmeta')->where('comment_id', $unrated)->where('meta_key', 'rating')->delete();

        $sara = $this->buyer($book);
        $app = Review::create(['book_id' => $book->id, 'customer_id' => $sara->id, 'name' => 'سارا م.', 'stars' => 5, 'text' => 'از همان صفحه‌های اول درگیرم کرد.', 'status' => 'approved']);
        $app->forceFill(['created_at' => now()->subDay()])->save();
        $app->refresh();
        Review::create(['book_id' => $book->id, 'customer_id' => $this->customer('09122222222')->id, 'name' => 'کیان ر.', 'stars' => 1, 'text' => 'در انتظار بررسی است.', 'status' => 'pending']);
        Review::create(['book_id' => $book->id, 'customer_id' => $this->customer('09123333333')->id, 'name' => 'کیان ر.', 'stars' => 1, 'text' => 'این یکی رد شده است.', 'status' => 'rejected']);

        $res = $this->getJson("/api/v1/books/{$book->id}/reviews", $this->as(null))->assertOk()
            ->assertExactJson([
                'summary' => ['avg' => 4.7, 'count' => 3],
                'items' => [
                    ['id' => "a-{$app->id}", 'name' => 'سارا م.', 'stars' => 5, 'text' => 'از همان صفحه‌های اول درگیرم کرد.', 'at' => $app->created_at->getTimestampMs(), 'mine' => false],
                    ['id' => "w-{$w1}", 'name' => 'علی ر.', 'stars' => 4, 'text' => 'ترجمه روان و خوش‌خوانی دارد.', 'at' => now('UTC')->sub('2 days')->startOfSecond()->getTimestampMs(), 'mine' => false],
                    ['id' => "w-{$w2}", 'name' => 'نرگس ط.', 'stars' => 5, 'text' => 'عالی & خواندنی', 'at' => now('UTC')->sub('5 days')->startOfSecond()->getTimestampMs(), 'mine' => false],
                ],
            ]);
        $this->assertStringNotContainsString('example.com', $res->getContent());
        $this->assertStringNotContainsString('محمدی', $res->getContent());

        // the book's rating follows the merged reviews
        $this->assertSame(4.7, $book->fresh()->rating);
        $this->assertSame(3, $book->fresh()->reviews_count);
        $this->getJson("/api/v1/books/{$book->id}")->assertJsonPath('rating', 4.7)->assertJsonPath('reviews', 3);

        // a book without a website product: app reviews only
        $plain = $this->book(['ebook' => 20000]);
        $this->getJson("/api/v1/books/{$plain->id}/reviews")->assertOk()->assertExactJson(['summary' => ['avg' => 0, 'count' => 0], 'items' => []]);
        $this->getJson('/api/v1/books/999999/reviews')->assertNotFound();
    }

    public function test_website_down_still_lists_app_reviews(): void
    {
        $book = $this->book(['ebook' => 30000], ['wc_product_id' => 4100, 'rating' => 4.5, 'reviews_count' => 10]);
        Review::create(['book_id' => $book->id, 'name' => 'سارا م.', 'stars' => 3, 'text' => 'متوسط بود ولی بد نبود.', 'status' => 'approved']);
        $this->wp()->getSchemaBuilder()->drop('wp_comments');

        $this->getJson("/api/v1/books/{$book->id}/reviews")->assertOk()
            ->assertJsonPath('summary', ['avg' => 3, 'count' => 1])
            ->assertJsonCount(1, 'items');
        $this->assertSame(4.5, $book->fresh()->rating); // last known numbers are kept while the website is unreachable
    }

    public function test_pending_review_is_visible_only_to_its_author(): void
    {
        $book = $this->book(['ebook' => 30000]);
        $sara = $this->buyer($book);
        $other = $this->customer('09124444444');

        $res = $this->postJson("/api/v1/books/{$book->id}/reviews", ['stars' => 4, 'text' => 'کتاب خوبی بود، پیشنهادش می‌کنم.'], $this->as($sara))
            ->assertCreated()
            ->assertJsonPath('message', 'نظر شما ثبت شد و پس از بررسی نمایش داده می‌شود.')
            ->assertJsonPath('review.name', 'سارا م.')
            ->assertJsonPath('review.stars', 4)
            ->assertJsonPath('review.text', 'کتاب خوبی بود، پیشنهادش می‌کنم.')
            ->assertJsonPath('review.mine', true)
            ->assertJsonPath('review.status', 'pending');
        $id = $res->json('review.id');
        $this->assertMatchesRegularExpression('/^a-\d+$/', $id);
        $this->assertIsInt($res->json('review.at'));

        $this->getJson("/api/v1/books/{$book->id}/reviews", $this->as(null))->assertOk()
            ->assertExactJson(['summary' => ['avg' => 0, 'count' => 0], 'items' => []]);
        $this->getJson("/api/v1/books/{$book->id}/reviews", $this->as($other))->assertOk()->assertJsonCount(0, 'items');
        $this->getJson("/api/v1/books/{$book->id}/reviews", ['Authorization' => 'Bearer 999|not-a-token'] + $this->as(null))->assertOk()->assertJsonCount(0, 'items');
        $this->getJson("/api/v1/books/{$book->id}/reviews", $this->as($sara))->assertOk()
            ->assertJsonPath('summary', ['avg' => 0, 'count' => 0])
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.id', $id)
            ->assertJsonPath('items.0.mine', true)
            ->assertJsonPath('items.0.status', 'pending');

        // approved: public, and still marked as the author's own (first) for them
        $approved = Review::create(['book_id' => $book->id, 'name' => 'رضا م.', 'stars' => 5, 'text' => 'یکی از بهترین‌ها.', 'status' => 'approved']);
        $approved->forceFill(['created_at' => now()->addMinute()])->save();
        app(ReviewService::class)->moderate(Review::whereKey((int) substr($id, 2))->get(), 'approved');
        $this->getJson("/api/v1/books/{$book->id}/reviews", $this->as(null))->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.id', "a-{$approved->id}")
            ->assertJsonPath('items.1.mine', false)
            ->assertJsonMissingPath('items.1.status');
        $this->getJson("/api/v1/books/{$book->id}/reviews", $this->as($sara))->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.id', $id)
            ->assertJsonPath('items.0.mine', true)
            ->assertJsonPath('items.0.status', 'approved')
            ->assertJsonPath('summary', ['avg' => 4.5, 'count' => 2]);
    }

    public function test_only_buyers_may_review(): void
    {
        $book = $this->book(['ebook' => 30000, 'print' => 90000]);
        $customer = $this->customer('09125555555');
        $body = ['stars' => 5, 'text' => 'نسخه چاپی‌اش را خریدم، عالی بود.'];

        $this->postJson("/api/v1/books/{$book->id}/reviews", $body, $this->as(null))->assertUnauthorized();
        $this->postJson("/api/v1/books/{$book->id}/reviews", $body, $this->as($customer))
            ->assertForbidden()->assertExactJson(['message' => 'نظر دادن برای خریداران این کتاب است.']);

        // an unpaid order does not count…
        $order = Order::create([
            'number' => 'HK-500100', 'customer_id' => $customer->id, 'status' => 'pending',
            'items' => [['book_id' => $book->id, 'format' => 'print', 'qty' => 1, 'price' => 90000, 'title' => $book->title]],
            'subtotal' => 90000, 'total' => 90000, 'pay_method' => 'gateway',
        ]);
        $this->postJson("/api/v1/books/{$book->id}/reviews", $body, $this->as($customer))->assertForbidden();

        // …a paid one (print books have no library entitlement) does
        $order->update(['status' => 'processing', 'paid_at' => now()]);
        $this->postJson("/api/v1/books/{$book->id}/reviews", $body, $this->as($customer))->assertCreated();
        $this->assertSame(1, Review::where('book_id', $book->id)->count());
    }

    public function test_posting_again_updates_the_review_and_resets_it_to_pending(): void
    {
        $book = $this->book(['ebook' => 30000]);
        $sara = $this->buyer($book);
        $first = $this->postJson("/api/v1/books/{$book->id}/reviews", ['stars' => 5, 'text' => 'نسخه اول نظر من درباره کتاب.'], $this->as($sara))->assertCreated();
        app(ReviewService::class)->moderate(Review::all(), 'approved');
        $this->assertSame(5.0, $book->fresh()->rating);
        $this->assertSame(1, $book->fresh()->reviews_count);

        $this->travel(2)->days();
        $second = $this->postJson("/api/v1/books/{$book->id}/reviews", ['stars' => 2, 'text' => 'نظرم عوض شد؛ پایانش ضعیف بود.'], $this->as($sara))
            ->assertCreated()
            ->assertJsonPath('review.id', $first->json('review.id'))
            ->assertJsonPath('review.stars', 2)
            ->assertJsonPath('review.status', 'pending');
        $this->assertGreaterThan($first->json('review.at'), $second->json('review.at'));

        $this->assertSame(1, Review::count());
        $review = Review::first();
        $this->assertSame('pending', $review->status);
        $this->assertSame('نظرم عوض شد؛ پایانش ضعیف بود.', $review->text);
        // it left the published reviews until approved again
        $this->assertSame(0.0, $book->fresh()->rating);
        $this->assertSame(0, $book->fresh()->reviews_count);
    }

    public function test_approval_recomputes_the_book_rating_with_website_reviews(): void
    {
        $book = $this->book(['ebook' => 30000], ['wc_product_id' => 4300]);
        $this->websiteReview(4300, 'علی رضایی', 3, 'متوسط', '3 days');
        $sara = $this->buyer($book);
        $this->postJson("/api/v1/books/{$book->id}/reviews", ['stars' => 5, 'text' => 'خیلی بیشتر از انتظارم بود.'], $this->as($sara))->assertCreated();
        $this->assertSame(0.0, $book->fresh()->rating); // pending reviews do not count

        $service = app(ReviewService::class);
        $service->moderate(Review::all(), 'approved');
        $this->assertSame(4.0, $book->fresh()->rating);
        $this->assertSame(2, $book->fresh()->reviews_count);

        $service->moderate(Review::all(), 'rejected');
        $this->assertSame(3.0, $book->fresh()->rating);
        $this->assertSame(1, $book->fresh()->reviews_count);
    }

    public function test_text_is_plain_and_links_are_rejected(): void
    {
        $book = $this->book(['ebook' => 30000]);
        $headers = $this->as($this->buyer($book));
        $url = "/api/v1/books/{$book->id}/reviews";

        $this->postJson($url, ['stars' => 5, 'text' => 'برای دانلود رایگان به http://example.com بروید'], $headers)
            ->assertUnprocessable()->assertJsonPath('message', 'لطفاً در متن نظر لینک نگذارید.');
        $this->postJson($url, ['stars' => 5, 'text' => 'نسخه کامل در WWW.example.ir هست'], $headers)
            ->assertUnprocessable()->assertJsonPath('message', 'لطفاً در متن نظر لینک نگذارید.');
        $this->postJson($url, ['stars' => 5, 'text' => '<b>عالی</b>'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('text'); // 5 characters once the tags are gone
        $this->postJson($url, ['stars' => 6, 'text' => 'امتیاز بیشتر از پنج ستاره'], $headers)
            ->assertUnprocessable()->assertJsonValidationErrors('stars');

        $this->postJson($url, ['stars' => 4, 'text' => "  <script>alert(1)</script><b>خواندنی</b> و دوست‌داشتنی بود\r\n\r\n\r\n\r\nممنون  "], $headers)
            ->assertCreated()
            ->assertJsonPath('review.text', "alert(1)خواندنی و دوست‌داشتنی بود\n\nممنون");
        // at most 5 posts a minute
        $this->postJson($url, ['stars' => 4, 'text' => 'یک بار دیگر، خیلی زود.'], $headers)->assertTooManyRequests();
    }
}
