<?php

namespace Tests\Feature\Api;

use App\Models\Payment;
use Illuminate\Support\Facades\Http;

class ReconcilePaymentsTest extends ApiTestCase
{
    public function test_a_paid_topup_without_callback_is_credited_once(): void
    {
        Http::fake([
            'gateway.zibal.ir/v1/request' => Http::response(['result' => 100, 'trackId' => 777]),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => 201, 'amount' => 300000, 'refNumber' => 'R-77']),
        ]);
        $customer = $this->signIn($this->customer());
        $this->postJson('/api/v1/wallet/topup', ['amount' => 30000])->assertCreated();

        // too fresh: the customer may still be on the bank page
        $this->artisan('hk:reconcile-payments')->assertSuccessful();
        $this->assertSame(0, $this->wallet()->balance($customer->wp_user_id));

        $this->travel(25)->minutes();
        $this->artisan('hk:reconcile-payments')->expectsOutputToContain('paid: 1')->assertSuccessful();
        $this->assertSame(30000, $this->wallet()->balance($customer->wp_user_id));
        $this->assertSame('paid', Payment::first()->status);

        // nothing pending any more → never credited twice
        $this->artisan('hk:reconcile-payments')->expectsOutputToContain('paid: 0')->assertSuccessful();
        $this->assertSame(30000, $this->wallet()->balance($customer->wp_user_id));
    }

    public function test_an_unpaid_gateway_order_is_marked_failed(): void
    {
        Http::fake([
            'gateway.zibal.ir/v1/request' => Http::response(['result' => 100, 'trackId' => 778]),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => 202, 'message' => 'not paid']),
        ]);
        $this->signIn($this->customer());
        $book = $this->book(['ebook' => 40000]);
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'gateway'])->assertCreated();

        $this->travel(25)->minutes();
        $this->artisan('hk:reconcile-payments')->expectsOutputToContain('failed: 1')->assertSuccessful();
        $this->assertSame('failed', Payment::first()->status);
        $this->assertSame('failed', Payment::first()->order->status);
        $this->getJson('/api/v1/library')->assertOk()->assertJsonCount(0, 'data');
    }
}
