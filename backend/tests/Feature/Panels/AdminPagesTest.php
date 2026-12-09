<?php

namespace Tests\Feature\Panels;

use App\Models\AudioChapter;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Every page of both panels renders with real-looking data (catches schema/column mistakes). */
class AdminPagesTest extends TestCase
{
    use RefreshDatabase;

    private Book $book;

    private BookFormat $ebook;

    private BookFormat $audio;

    private Customer $customer;

    private Order $order;

    private Payment $payment;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        $category = Category::create(['name' => 'رمان', 'slug' => 'novel', 'icon_key' => 'novel', 'sort' => 1]);
        $this->book = Book::create([
            'title' => 'بوف کور', 'slug' => 'بوف-کور', 'author' => 'صادق هدایت', 'category_id' => $category->id,
            'tags' => ['کلاسیک'], 'status' => 'published', 'year' => 1315,
        ]);
        $this->ebook = BookFormat::create(['book_id' => $this->book->id, 'type' => 'ebook', 'price' => 85000, 'old_price' => 120000, 'meta' => 'PDF · ۱۲۸ صفحه']);
        $this->ebook->forceFill(['file_path' => 'books/1.enc.json', 'file_size' => 2_500_000, 'file_kind' => 'pdf'])->save();
        $this->audio = BookFormat::create(['book_id' => $this->book->id, 'type' => 'audio', 'price' => 95000, 'duration_sec' => 3725]);
        AudioChapter::create(['book_format_id' => $this->audio->id, 'sort' => 1, 'title' => 'فصل اول', 'duration_sec' => 1800, 'file_path' => 'audio/1/2/a.mp3']);
        BookFormat::create(['book_id' => $this->book->id, 'type' => 'print', 'price' => 180000, 'stock' => 12]);

        $this->customer = Customer::create(['wp_user_id' => 501, 'name' => 'کیان رضایی', 'phone' => '09121234567', 'email' => 'kian@example.com']);
        Device::create(['customer_id' => $this->customer->id, 'device_id' => 'dev-1', 'name' => 'iPhone 15', 'platform' => 'ios', 'last_seen_at' => now()]);
        $this->order = Order::create([
            'number' => 'HK-100200', 'customer_id' => $this->customer->id, 'status' => 'paid',
            'items' => [
                ['book_id' => $this->book->id, 'format' => 'print', 'qty' => 2, 'price' => 180000, 'title' => 'بوف کور'],
                ['book_id' => $this->book->id, 'format' => 'ebook', 'qty' => 1, 'price' => 85000],
            ],
            'subtotal' => 445000, 'packaging' => 0, 'shipping' => 0, 'total' => 445000, 'free_shipping' => true,
            'pay_method' => 'wallet', 'ship_method' => 'post', 'paid_at' => now(),
            'address' => ['title' => 'خانه', 'province' => 'تهران', 'city' => 'تهران', 'line' => 'خیابان ولیعصر', 'plaque' => '12', 'unit' => '4', 'postal' => '1435913411', 'receiver' => 'کیان رضایی', 'phone' => '09121234567'],
        ]);
        $this->payment = Payment::create(['customer_id' => $this->customer->id, 'kind' => 'topup', 'amount' => 200000, 'status' => 'paid', 'track_id' => '123', 'payload' => ['result' => 100]]);
        $this->ticket = Ticket::create(['customer_id' => $this->customer->id, 'subject' => 'کتاب باز نمی‌شود', 'order_id' => $this->order->id, 'book_id' => $this->book->id, 'last_message_at' => now()]);
        $this->ticket->messages()->create(['author' => 'customer', 'body' => 'سلام، کتاب بوف کور باز نمی‌شود.']);
    }

    public function test_super_admin_pages_render(): void
    {
        $this->actingAs(User::factory()->super()->create());

        $pages = [
            '/admin',
            '/admin/books',
            '/admin/books/create',
            "/admin/books/{$this->book->id}/edit",
            "/admin/books/{$this->book->id}/book-formats/create",
            "/admin/books/{$this->book->id}/book-formats/{$this->ebook->id}/edit",
            "/admin/books/{$this->book->id}/book-formats/{$this->audio->id}/edit",
            '/admin/categories',
            '/admin/home-items',
            '/admin/orders',
            "/admin/orders/{$this->order->id}",
            "/admin/orders/{$this->order->id}/edit",
            '/admin/customers',
            "/admin/customers/{$this->customer->id}",
            '/admin/payments',
            "/admin/payments/{$this->payment->id}",
            '/admin/tickets',
            "/admin/tickets/{$this->ticket->id}",
            '/admin/devices',
            '/admin/users',
            '/admin/packaging-tiers',
            '/admin/shipping-methods',
            '/admin/shipping-offers',
            '/admin/shipping-preview',
        ];
        foreach ($pages as $url) {
            $this->get($url)->assertOk();
        }

        $this->get("/admin/books/{$this->book->id}/book-formats/{$this->ebook->id}/edit")->assertSee('فایل رمزنگاری شد');
        $this->get("/admin/orders/{$this->order->id}")->assertSee('HK-100200')->assertSee('کد پستی 1435913411');
        $this->get('/admin/shipping-preview')->assertSee('پیش‌نمایش محاسبه');
        $this->get('/admin/orders')->assertDontSee('کسری موجودی');
        $this->get("/admin/payments/{$this->payment->id}")->assertSee('واریز به کیف پول')->assertSee('هنوز واریز نشده');

        // a paid print order that found no stock: red badge on the list and the order page
        $this->order->update(['stock_short' => true]);
        $this->get('/admin/orders')->assertSee('کسری موجودی');
        $this->get("/admin/orders/{$this->order->id}")->assertSee('کسری موجودی');
    }

    public function test_content_admin_pages_render(): void
    {
        $this->actingAs(User::factory()->content()->create());

        foreach ([
            '/content',
            '/content/books',
            '/content/books/create',
            "/content/books/{$this->book->id}/edit",
            "/content/books/{$this->book->id}/book-formats/{$this->audio->id}/edit",
            '/content/categories',
            '/content/home-items',
        ] as $url) {
            $this->get($url)->assertOk();
        }
    }
}
