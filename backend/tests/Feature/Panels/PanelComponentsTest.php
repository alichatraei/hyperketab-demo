<?php

namespace Tests\Feature\Panels;

use App\Contracts\WalletGateway;
use App\Filament\Admin\Pages\ShippingPreview;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Admin\Resources\Customers\RelationManagers\DevicesRelationManager;
use App\Filament\Admin\Resources\Customers\RelationManagers\OrdersRelationManager;
use App\Filament\Admin\Resources\Tickets\Pages\EditTicket;
use App\Filament\Admin\Widgets\LatestOrders;
use App\Filament\Admin\Widgets\StoreOverview;
use App\Filament\Content\Widgets\CatalogOverview;
use App\Filament\Shared\Resources\Books\Pages\EditBook;
use App\Filament\Shared\Resources\Books\RelationManagers\FormatsRelationManager;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\EditBookFormat;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\RelationManagers\ChaptersRelationManager;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Lazy parts of the panels (relation managers, widgets) and the actions that change data. */
class PanelComponentsTest extends TestCase
{
    use RefreshDatabase;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs(User::factory()->super()->create());
        Filament::setCurrentPanel('admin');
        $this->customer = Customer::create(['wp_user_id' => 77, 'name' => 'سارا', 'phone' => '09120000000']);
    }

    public function test_dashboard_widgets_render(): void
    {
        $order = Order::create([
            'number' => 'HK-1', 'customer_id' => $this->customer->id, 'status' => 'paid', 'items' => [['book_id' => 1, 'format' => 'print', 'qty' => 1, 'price' => 100000]],
            'subtotal' => 100000, 'total' => 160000, 'packaging' => 15000, 'shipping' => 45000, 'pay_method' => 'gateway', 'ship_method' => 'post', 'paid_at' => now(),
        ]);
        Payment::create(['customer_id' => $this->customer->id, 'kind' => 'topup', 'amount' => 250000, 'status' => 'paid']);

        Livewire::test(StoreOverview::class)
            ->assertSee('سفارش‌های پرداخت‌شده امروز')
            ->assertSee('۱۶۰٬۰۰۰ تومان')        // today's revenue
            ->assertSee('۲۵۰٬۰۰۰ تومان');       // top-ups this month
        Livewire::test(LatestOrders::class)->assertCanSeeTableRecords([$order]);

        Filament::setCurrentPanel('content');
        Livewire::test(CatalogOverview::class)->assertSee('کتاب منتشرشده');
    }

    public function test_book_relation_managers_render(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('audio/x.mp3', 'ID3 fake audio');
        $book = Book::create(['title' => 'سمفونی مردگان', 'slug' => 'سمفونی-مردگان', 'status' => 'draft']);
        $ebook = BookFormat::create(['book_id' => $book->id, 'type' => 'ebook', 'price' => 90000]);
        $audio = BookFormat::create(['book_id' => $book->id, 'type' => 'audio', 'price' => 120000]);
        $chapter = $audio->chapters()->create(['title' => 'فصل یک', 'sort' => 1, 'duration_sec' => 600, 'file_path' => 'audio/x.mp3']);

        Livewire::test(FormatsRelationManager::class, ['ownerRecord' => $book, 'pageClass' => EditBook::class])
            ->assertCanSeeTableRecords([$ebook, $audio])
            ->assertSee('هنوز فایلی بارگذاری نشده است');

        Livewire::test(ChaptersRelationManager::class, ['ownerRecord' => $audio, 'pageClass' => EditBookFormat::class])
            ->assertCanSeeTableRecords([$chapter])
            ->callTableAction('edit', $chapter, data: ['title' => 'فصل اول', 'duration_sec' => 900])
            ->assertHasNoTableActionErrors();

        $this->assertSame('audio/x.mp3', $chapter->fresh()->file_path, 'editing keeps the hidden file_path');
        $this->assertSame(900, (int) $audio->fresh()->duration_sec, 'format duration = sum of chapters');
        $this->assertFalse(ChaptersRelationManager::canViewForRecord($ebook, EditBookFormat::class));
    }

    public function test_customer_wallet_credit_and_debit(): void
    {
        $wallet = app(WalletGateway::class);

        Livewire::test(ViewCustomer::class, ['record' => $this->customer->getRouteKey()])
            ->assertSee('کیف پول')
            ->callAction('credit', data: ['amount' => 50000, 'note' => 'هدیه'])
            ->assertHasNoActionErrors()
            ->callAction('debit', data: ['amount' => 20000, 'note' => 'اصلاح'])
            ->assertHasNoActionErrors();
        $this->assertSame(30000, $wallet->balance(77));

        // more than the balance → refused, nothing changes
        Livewire::test(ViewCustomer::class, ['record' => $this->customer->getRouteKey()])
            ->callAction('debit', data: ['amount' => 999999, 'note' => 'x'])
            ->assertNotified('موجودی کافی نیست');
        $this->assertSame(30000, $wallet->balance(77));

        $this->get("/admin/customers/{$this->customer->id}")->assertOk()->assertSee('۳۰٬۰۰۰ تومان')->assertSee('هدیه');
    }

    public function test_customer_page_survives_an_unreachable_website(): void
    {
        $this->app->instance(WalletGateway::class, new class implements WalletGateway
        {
            public function balance(int $wpUserId): int
            {
                throw new RuntimeException('timeout');
            }

            public function transactions(int $wpUserId, int $limit = 50): array
            {
                throw new RuntimeException('timeout');
            }

            public function credit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
            {
                throw new RuntimeException('timeout');
            }

            public function debit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
            {
                throw new RuntimeException('timeout');
            }

            public function findByMarker(int $wpUserId, string $marker): ?string
            {
                throw new RuntimeException('timeout');
            }
        });

        $this->get("/admin/customers/{$this->customer->id}")->assertOk()->assertSee('ارتباط با کیف پول سایت برقرار نشد');

        Livewire::test(ViewCustomer::class, ['record' => $this->customer->getRouteKey()])
            ->callAction('credit', data: ['amount' => 1000, 'note' => 'x'])
            ->assertNotified('ارتباط با کیف پول سایت برقرار نشد');
    }

    public function test_customer_relation_managers_and_device_revoke(): void
    {
        $device = Device::create(['customer_id' => $this->customer->id, 'device_id' => 'abc', 'name' => 'Pixel', 'platform' => 'android']);

        Livewire::test(OrdersRelationManager::class, ['ownerRecord' => $this->customer, 'pageClass' => ViewCustomer::class])->assertOk();
        Livewire::test(DevicesRelationManager::class, ['ownerRecord' => $this->customer, 'pageClass' => ViewCustomer::class])
            ->assertCanSeeTableRecords([$device])
            ->callTableAction('revoke', $device);

        $this->assertNotNull($device->fresh()->revoked_at);
    }

    public function test_answering_a_ticket_marks_it_answered(): void
    {
        $ticket = Ticket::create(['customer_id' => $this->customer->id, 'subject' => 'سؤال', 'body' => 'متن']);

        Livewire::test(EditTicket::class, ['record' => $ticket->getRouteKey()])
            ->fillForm(['answer' => 'پاسخ پشتیبانی'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('answered', $ticket->fresh()->status);
        $this->assertSame('پاسخ پشتیبانی', $ticket->fresh()->answer);
    }

    public function test_shipping_preview_uses_the_calculator(): void
    {
        // seeded rules: 2 books → packaging 22,000; post 45,000 + 5,000; offers: ≥300,000 toman or ≥3 books
        Livewire::test(ShippingPreview::class)
            ->fillForm(['amount' => 200000, 'count' => 2, 'method' => 'post', 'city' => 'شیراز'])
            ->assertSee('۲۲٬۰۰۰ تومان')
            ->assertSee('۵۰٬۰۰۰ تومان')
            ->assertSee('۷۲٬۰۰۰ تومان')
            ->assertSee('بازگشت و خرید بیشتر')
            ->fillForm(['amount' => 350000, 'count' => 2])
            ->assertSee('ارسال و بسته‌بندی این سفارش رایگان است.');
    }
}
