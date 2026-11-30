<?php

namespace Tests\Feature\Api;

use App\Contracts\WalletGateway;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Support\Facades\Http;
use Tests\Support\FlakyWallet;

/** H2: a wallet credit/debit whose answer is lost is found by its marker, never repeated. */
class WalletIdempotencyTest extends ApiTestCase
{
    private function flaky(...$args): FlakyWallet
    {
        $flaky = new FlakyWallet($this->wallet(), ...$args);
        $this->app->instance(WalletGateway::class, $flaky);

        return $flaky;
    }

    private function fakeZibal(): void
    {
        Http::fake([
            'gateway.zibal.ir/v1/request' => Http::response(['result' => 100, 'trackId' => 777]),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => 201, 'amount' => 300000, 'refNumber' => 'R-77']),
        ]);
    }

    public function test_a_topup_whose_credit_answer_is_lost_is_credited_exactly_once(): void
    {
        $this->fakeZibal();
        $flaky = $this->flaky(failCredits: 1);
        $customer = $this->signIn($this->customer());
        $this->postJson('/api/v1/wallet/topup', ['amount' => 30000])->assertCreated();

        // the credit lands, then the call times out: the verified payment stays paid, the credit is "to check"
        $this->get('/payments/zibal/callback?trackId=777&success=1')->assertRedirectContains('ok=1');
        $payment = Payment::first();
        $this->assertSame('paid', $payment->status);
        $this->assertNull($payment->credited_at);
        $this->assertSame(30000, $this->wallet()->balance($customer->wp_user_id));

        // a second callback and the reconcile job find the marker instead of crediting again
        $this->get('/payments/zibal/callback?trackId=777&success=1')->assertRedirectContains('ok=1');
        $this->travel(25)->minutes();
        $this->artisan('hk:reconcile-payments')->assertSuccessful();
        $this->artisan('hk:reconcile-payments')->assertSuccessful();

        $this->assertSame(30000, $this->wallet()->balance($customer->wp_user_id));
        $this->assertSame(1, $flaky->credits);
        $row = $this->wp()->table('wp_woo_wallet_transactions')->where('type', 'credit')->sole();
        $this->assertStringContainsString("[HK-PAY-{$payment->id}]", $row->details);
        $this->assertStringContainsString('R-77', $row->details);
        $payment->refresh();
        $this->assertNotNull($payment->credited_at);
        $this->assertSame((string) $row->transaction_id, $payment->wallet_txn);
    }

    public function test_a_topup_the_wallet_refused_is_credited_by_the_reconcile_job_once(): void
    {
        $this->fakeZibal();
        $flaky = $this->flaky(failCredits: 1, landBeforeFailing: false);
        $customer = $this->signIn($this->customer());
        $this->postJson('/api/v1/wallet/topup', ['amount' => 30000])->assertCreated();

        $this->get('/payments/zibal/callback?trackId=777&success=1')->assertRedirectContains('ok=1');
        $this->assertSame(0, $this->wallet()->balance($customer->wp_user_id));
        $this->assertNull(Payment::first()->credited_at);

        // owed until it is in the wallet, whatever the age
        $this->travel(5)->days();
        $this->artisan('hk:reconcile-payments')->expectsOutputToContain('top-ups credited: 1')->assertSuccessful();
        $this->artisan('hk:reconcile-payments')->expectsOutputToContain('top-ups credited: 0')->assertSuccessful();
        $this->assertSame(30000, $this->wallet()->balance($customer->wp_user_id));
        $this->assertSame(1, $flaky->credits);
        $this->assertNotNull(Payment::first()->credited_at);
    }

    public function test_a_wallet_order_whose_debit_answer_is_lost_ends_paid_and_debited_once(): void
    {
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 100000);
        $book = $this->book(['ebook' => 40000]);
        $flaky = $this->flaky(failDebits: 1);

        $res = $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'wallet'])
            ->assertCreated()->assertJsonPath('order.status', 'delivered');

        $order = Order::where('number', $res->json('orderId'))->firstOrFail();
        $this->assertNotNull($order->paid_at);
        $this->assertTrue($customer->owns($book->id, 'ebook'));
        $this->assertSame(60000, $this->wallet()->balance($customer->wp_user_id));
        $this->assertSame(1, $flaky->debits);
        $debit = $this->wp()->table('wp_woo_wallet_transactions')->where('type', 'debit')->sole();
        $this->assertStringContainsString("[HK-ORD-{$order->number}]", $debit->details);
        $payment = Payment::sole();
        $this->assertSame(['wallet', 'paid', (string) $debit->transaction_id], [$payment->gateway, $payment->status, $payment->wallet_txn]);

        $this->travel(25)->minutes();
        $this->artisan('hk:reconcile-payments')->assertSuccessful();
        $this->assertSame(60000, $this->wallet()->balance($customer->wp_user_id));
    }

    public function test_a_wallet_debit_that_never_landed_fails_the_order_without_taking_money(): void
    {
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 100000);
        $book = $this->book(['ebook' => 40000]);
        $this->flaky(failDebits: 1, landBeforeFailing: false);

        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'wallet'])
            ->assertStatus(502)->assertJson(['message' => 'پرداخت از کیف پول انجام نشد. چند لحظه بعد دوباره تلاش کنید.']);

        $this->assertSame('failed', Order::sole()->status);
        $this->assertSame(100000, $this->wallet()->balance($customer->wp_user_id));
        $this->assertSame(0, Entitlement::count());

        // the reconcile job looks once more for a late debit, then closes the payment
        $this->travel(25)->minutes();
        $this->artisan('hk:reconcile-payments')->expectsOutputToContain('wallet orders voided: 1')->assertSuccessful();
        $this->assertSame('failed', Payment::sole()->status);
        $this->assertSame('failed', Order::sole()->status);
        $this->assertSame(100000, $this->wallet()->balance($customer->wp_user_id));
    }

    public function test_an_unclear_wallet_debit_is_left_pending_and_settled_by_the_reconcile_job(): void
    {
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 100000);
        $book = $this->book(['ebook' => 40000]);
        $flaky = $this->flaky(failDebits: 1, failLookups: 1);

        $res = $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'wallet'])
            ->assertStatus(502)->assertJsonPath('code', 'payment_pending');
        $order = Order::where('number', $res->json('orderId'))->firstOrFail();
        $this->assertSame('pending', $order->status);
        $this->assertSame('pending', Payment::sole()->status);

        $this->travel(25)->minutes();
        $this->artisan('hk:reconcile-payments')->expectsOutputToContain('wallet orders settled: 1')->assertSuccessful();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame('paid', Payment::sole()->status);
        $this->assertTrue($customer->owns($book->id, 'ebook'));
        $this->assertSame(60000, $this->wallet()->balance($customer->wp_user_id));
        $this->assertSame(1, $flaky->debits);
    }

    public function test_insufficient_balance_still_fails_cleanly(): void
    {
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 50000);
        $book = $this->book(['ebook' => 40000]);
        // the balance drops between the check and the debit (spent on the website meanwhile)
        $this->app->instance(WalletGateway::class, new class($this->wallet()) extends FlakyWallet
        {
            public function balance(int $wpUserId): int
            {
                return 100000;
            }
        });
        $this->walletRow($customer->wp_user_id, 'debit', 30000);

        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'wallet'])
            ->assertStatus(422)->assertJsonPath('code', 'insufficient_balance');
        $this->assertSame('failed', Order::sole()->status);
        $this->assertSame('failed', Payment::sole()->status);
        $this->assertSame(20000, $this->wallet()->balance($customer->wp_user_id));
    }
}
