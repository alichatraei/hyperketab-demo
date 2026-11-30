<?php

namespace Tests\Feature\Panels;

use App\Filament\Shared\Resources\Reviews\Pages\ListReviews;
use App\Models\Book;
use App\Models\Customer;
use App\Models\Review;
use App\Models\User;
use Database\Seeders\Dev\WordPressSchema;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\WordPressDatabase;
use Tests\TestCase;

/** «نظرها» in both panels: moderation recomputes the book rating (app + website reviews). */
class ReviewsPanelTest extends TestCase
{
    use RefreshDatabase, WordPressDatabase;

    private Book $book;

    private Review $pending;

    private Review $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWordPress();
        $this->book = Book::create(['title' => 'بوف کور', 'slug' => 'بوف-کور', 'status' => 'published', 'wc_product_id' => 900]);
        WordPressSchema::review($this->wp(), 900, 'علی رضایی', 2, 'نظر سایت');
        $customer = Customer::create(['wp_user_id' => 501, 'name' => 'سارا محمدی', 'phone' => '09121234567']);
        $this->pending = Review::create(['book_id' => $this->book->id, 'customer_id' => $customer->id, 'name' => 'سارا م.', 'stars' => 5, 'text' => 'یکی از بهترین رمان‌های فارسی.', 'status' => 'pending']);
        $this->other = Review::create(['book_id' => $this->book->id, 'name' => 'رضا م.', 'stars' => 4, 'text' => 'فضای تاریک و عجیبی دارد.', 'status' => 'pending']);
    }

    public function test_resource_loads_in_both_panels(): void
    {
        $this->actingAs(User::factory()->super()->create());
        $this->get('/admin/reviews')->assertOk()->assertSee('نظرها')->assertSee('یکی از بهترین رمان‌های فارسی.')->assertSee('در انتظار بررسی')->assertSee('۲');
        $this->get('/content/reviews')->assertOk()->assertSee('سارا م.');

        $this->actingAs(User::factory()->content()->create());
        $this->get('/content/reviews')->assertOk()->assertSee('بوف کور')->assertSee('فضای تاریک و عجیبی دارد.');
        $this->get('/admin/reviews')->assertForbidden();
    }

    public function test_approve_and_reject_actions_recompute_the_rating(): void
    {
        $this->actingAs(User::factory()->content()->create());
        Filament::setCurrentPanel('content');

        Livewire::test(ListReviews::class)
            ->assertCanSeeTableRecords([$this->pending, $this->other])
            ->mountTableAction('view', $this->other)
            ->assertSee('فضای تاریک و عجیبی دارد.')
            ->assertSee('★★★★☆')
            ->unmountTableAction()
            ->filterTable('status', 'pending')
            ->assertCanSeeTableRecords([$this->pending, $this->other])
            ->callTableAction('approve', $this->pending)
            ->assertNotified();
        $this->assertSame('approved', $this->pending->fresh()->status);
        $this->assertSame(3.5, $this->book->fresh()->rating);            // (5 + website 2) / 2
        $this->assertSame(2, $this->book->fresh()->reviews_count);

        Livewire::test(ListReviews::class)
            ->callTableBulkAction('approve', [$this->pending, $this->other]);
        $this->assertSame('approved', $this->other->fresh()->status);
        $this->assertSame(3.7, $this->book->fresh()->rating);            // (5 + 4 + 2) / 3
        $this->assertSame(3, $this->book->fresh()->reviews_count);

        $this->actingAs(User::factory()->super()->create());
        Filament::setCurrentPanel('admin');
        Livewire::test(ListReviews::class)
            ->callTableBulkAction('reject', [$this->pending, $this->other]);
        $this->assertSame('rejected', $this->pending->fresh()->status);
        $this->assertSame(2.0, $this->book->fresh()->rating);
        $this->assertSame(1, $this->book->fresh()->reviews_count);
    }
}
