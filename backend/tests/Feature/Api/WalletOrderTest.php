<?php

namespace Tests\Feature\Api;

use App\Models\Entitlement;
use App\Models\Order;
use Illuminate\Support\Facades\Http;

class WalletOrderTest extends ApiTestCase
{
    public function test_wallet_order_debits_terawallet_and_grants_the_books(): void
    {
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 200000);
        $this->walletRow($customer->wp_user_id, 'debit', 999999, deleted: true); // ignored
        $ebook = $this->book(['ebook' => [32000, 40000]]);
        $audio = $this->book(['audio' => 48000]);

        $res = $this->postJson('/api/v1/orders', [
            'items' => [
                ['book_id' => $ebook->id, 'format' => 'ebook', 'qty' => 3, 'price' => 1], // client prices/qty are ignored
                ['bookId' => (string) $audio->id, 'format' => 'audio'],
            ],
            'pay' => 'wallet',
        ])->assertCreated()
            ->assertJsonPath('paymentUrl', null)
            ->assertJsonPath('order.status', 'delivered')
            ->assertJsonPath('order.subtotal', 88000)
            ->assertJsonPath('order.discount', 8000)
            ->assertJsonPath('order.total', 80000)
            ->assertJsonPath('order.items.0', ['bookId' => (string) $ebook->id, 'format' => 'ebook', 'qty' => 1, 'price' => 32000, 'title' => $ebook->title]);

        $order = Order::where('number', $res->json('orderId'))->firstOrFail();
        $this->assertNotNull($order->paid_at);
        $this->assertNotNull($order->wc_order_id); // copied to WooCommerce (fake)
        $this->assertTrue($customer->owns($ebook->id, 'ebook'));
        $this->assertTrue($customer->owns($audio->id, 'audio'));

        $this->assertSame(120000, $this->wallet()->balance($customer->wp_user_id));
        $debit = $this->wp()->table('wp_woo_wallet_transactions')->where('type', 'debit')->where('deleted', 0)->first();
        $this->assertEquals(80000, $debit->amount);
        $this->assertStringContainsString($order->number, $debit->details);
        $this->assertSame('120000', $this->usermeta($customer->wp_user_id, '_current_woo_wallet_balance'));

        $this->getJson('/api/v1/wallet')->assertOk()->assertJsonPath('balance', 120000)->assertJsonPath('transactions.0.amount', -80000);
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonPath('data.0.id', $order->number);
        $this->getJson('/api/v1/orders/'.$order->number)->assertOk()->assertJsonPath('pay', 'wallet');

        // buying the same ebook again: already owned → nothing left to buy
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $ebook->id, 'format' => 'ebook']], 'pay' => 'wallet'])
            ->assertStatus(422)->assertJson(['message' => 'همه کتاب‌های این سبد را قبلاً خریده‌اید و در کتابخانه شما هستند.']);
    }

    public function test_insufficient_balance_is_422_and_changes_nothing(): void
    {
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 10000);
        $book = $this->book(['ebook' => 32000]);

        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'wallet'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'insufficient_balance')
            ->assertJsonPath('balance', 10000)
            ->assertJsonPath('needed', 32000)
            ->assertJsonStructure(['message']);

        $this->assertSame(0, Order::count());
        $this->assertSame(0, Entitlement::count());
        $this->assertSame(10000, $this->wallet()->balance($customer->wp_user_id));
    }

    public function test_print_order_with_coupon_packaging_and_shipping(): void
    {
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 500000);
        $book = $this->book(['print' => [100000, null, ['stock' => 5, 'wc_product_id' => 777]]]);
        $address = ['receiver' => 'کیان', 'phone' => '09121234567', 'province' => 'فارس', 'city' => 'شیراز', 'line' => 'خیابان زند', 'postal' => '7134567890'];

        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'print']], 'pay' => 'wallet'])
            ->assertStatus(422)->assertJson(['message' => 'برای ارسال کتاب چاپی، نشانی کامل را وارد کنید.']);
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'print']], 'pay' => 'wallet', 'ship' => 'courier', 'address' => $address])
            ->assertStatus(422)->assertJson(['message' => 'روش ارسال انتخاب‌شده برای این شهر در دسترس نیست.']);
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'print']], 'pay' => 'wallet', 'ship' => 'post', 'address' => $address, 'expected' => ['total' => 1]])
            ->assertStatus(409)->assertJsonPath('total', 160000);

        $this->postJson('/api/v1/orders', [
            'items' => [['book_id' => $book->id, 'format' => 'print', 'qty' => 1]],
            'coupon' => 'HYPER10', 'ship' => 'post', 'address' => $address, 'pay' => 'wallet', 'expected' => ['total' => 150000],
        ])->assertCreated()
            ->assertJsonPath('order.status', 'processing')
            ->assertJsonPath('order.couponOff', 10000)
            ->assertJsonPath('order.packaging', 15000)
            ->assertJsonPath('order.shipping', 45000)
            ->assertJsonPath('order.freeShipping', false)
            ->assertJsonPath('order.total', 150000) // 100,000 − 10,000 + 15,000 + 45,000
            ->assertJsonPath('order.address.city', 'شیراز');

        $this->assertSame(350000, $this->wallet()->balance($customer->wp_user_id));
        $this->assertSame(4, $book->formats()->first()->stock);
        $this->assertSame(0, Entitlement::count()); // print only
    }

    public function test_a_print_order_paid_after_the_stock_ran_out_is_paid_and_flagged(): void
    {
        Http::fake([
            'gateway.zibal.ir/v1/request' => Http::response(['result' => 100, 'trackId' => 4242]),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => 100, 'amount' => 1600000, 'refNumber' => 'R-1']),
        ]);
        $book = $this->book(['print' => [100000, null, ['stock' => 1]]]);
        $address = ['receiver' => 'کیان', 'phone' => '09121234567', 'province' => 'فارس', 'city' => 'شیراز', 'line' => 'خیابان زند', 'postal' => '7134567890'];
        $order = ['items' => [['book_id' => $book->id, 'format' => 'print']], 'ship' => 'post', 'address' => $address];

        // A goes to the bank with the last copy…
        $this->signIn($this->customer('09121111111'));
        $number = $this->postJson('/api/v1/orders', $order + ['pay' => 'gateway'])->assertCreated()->json('orderId');
        // …meanwhile B buys it from the wallet
        $b = $this->signIn($this->customer('09122222222'));
        $this->walletRow($b->wp_user_id, 'credit', 500000);
        $this->postJson('/api/v1/orders', $order + ['pay' => 'wallet'])->assertCreated()->assertJsonPath('order.status', 'processing');
        $this->assertSame(0, $book->formats()->first()->stock);

        // A's payment still counts: paid, stock never below zero, flagged for the admin
        $this->get('/payments/zibal/callback?trackId=4242&success=1')->assertRedirectContains('ok=1');
        $paid = Order::where('number', $number)->first();
        $this->assertNotNull($paid->paid_at);
        $this->assertSame('processing', $paid->status);
        $this->assertTrue($paid->stock_short);
        $this->assertSame(0, $book->formats()->first()->stock);
        $this->assertFalse(Order::where('number', '!=', $number)->first()->stock_short);
    }

    public function test_an_edition_without_its_file_is_upcoming_and_cannot_be_ordered(): void
    {
        $this->signIn($this->customer());
        $book = $this->book(['print' => 100000, 'ebook' => 50000, 'audio' => 70000, 'summary' => 20000], ready: false);

        $this->getJson('/api/v1/catalog')->assertOk()->assertJsonPath('data.0.formats.*.key', ['print'])
            ->assertJsonPath('data.0.upcoming.*.key', ['ebook', 'audio', 'summary']);
        foreach (['ebook', 'audio'] as $format) {
            $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => $format]], 'pay' => 'wallet'])
                ->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'به‌زودی آماده می‌شود'));
        }
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'summary']], 'pay' => 'wallet'])->assertStatus(422);
        $this->assertSame(0, Order::count());
    }
}
