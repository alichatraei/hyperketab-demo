<?php

namespace Tests\Feature\Panels;

use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Admin\Resources\Customers\RelationManagers\EntitlementsRelationManager;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\User;
use App\Services\ReaderCrypto;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Api\ApiTestCase;

/** «کتابخانه دیجیتال» on a customer's page: an admin gives an ebook or audiobook without an order, and can take back only what was given. */
class GrantEditionTest extends ApiTestCase
{
    public function test_an_admin_gives_an_edition_that_opens_in_the_app_like_a_bought_one(): void
    {
        $admin = User::factory()->super()->create(['name' => 'مدیر فروش']);
        $this->actingAs($admin);
        Filament::setCurrentPanel('admin');
        $customer = $this->customer('09121234567');
        $book = $this->book(['ebook' => 30000, 'audio' => 20000]);
        $printOnly = $this->book(['print' => 90000]);

        $this->get("/admin/customers/{$customer->id}")->assertOk()->assertSee('کتابخانه دیجیتال');

        $manager = Livewire::test(EntitlementsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class]);
        $manager->assertOk()
            ->callAction(TestAction::make('create')->table(), ['book_id' => $book->id, 'format' => 'ebook', 'note' => 'جبران مشکل خرید'])
            ->assertHasNoFormErrors();

        $given = Entitlement::where('customer_id', $customer->id)->sole();
        $this->assertSame([$book->id, 'ebook', null, $admin->id, 'جبران مشکل خرید'],
            [$given->book_id, $given->format, $given->order_id, $given->granted_by, $given->note]);

        // the same edition twice, or a print-only book, is refused
        $manager->callAction(TestAction::make('create')->table(), ['book_id' => $book->id, 'format' => 'ebook'])
            ->assertHasFormErrors(['format']);
        Livewire::test(EntitlementsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->callAction(TestAction::make('create')->table(), ['book_id' => $printOnly->id, 'format' => 'ebook'])
            ->assertHasFormErrors(['format']);
        $this->assertSame(1, Entitlement::count());

        // in the app: in the library, and the reader opens it with no order number
        $this->signIn($customer);
        $this->getJson('/api/v1/library')->assertOk()->assertJsonPath('data.0.book.id', (string) $book->id);
        app(ReaderCrypto::class)->encryptBytes($book->formats->firstWhere('type', 'ebook'), "%PDF-1.4\nthe whole book");
        $this->withHeaders(['X-Device-Id' => 'dev-1', 'X-Platform' => 'android'])->postJson("/api/v1/license/{$book->id}")
            ->assertOk()->assertJsonPath('orderId', null);
    }

    public function test_only_given_editions_can_be_taken_back(): void
    {
        $this->actingAs(User::factory()->super()->create());
        Filament::setCurrentPanel('admin');
        $customer = $this->customer('09121234567');
        [$a, $b] = [$this->book(), $this->book()];
        $order = Order::create(['number' => 'HK-100200', 'customer_id' => $customer->id, 'status' => 'delivered', 'items' => [], 'subtotal' => 0, 'total' => 0, 'pay_method' => 'wallet']);
        $bought = Entitlement::create(['customer_id' => $customer->id, 'book_id' => $a->id, 'format' => 'ebook', 'order_id' => $order->id]);
        $given = Entitlement::create(['customer_id' => $customer->id, 'book_id' => $b->id, 'format' => 'ebook']);

        Livewire::test(EntitlementsRelationManager::class, ['ownerRecord' => $customer, 'pageClass' => ViewCustomer::class])
            ->assertCanSeeTableRecords([$bought, $given])
            ->assertSee('سفارش HK-100200')
            ->assertActionHidden(TestAction::make('delete')->table($bought))
            ->callAction(TestAction::make('delete')->table($given));

        $this->assertModelExists($bought);
        $this->assertModelMissing($given);
    }
}
