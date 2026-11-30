<?php

namespace Tests\Feature\Api;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class TopupTest extends ApiTestCase
{
    public function test_topup_callback_credits_the_terawallet(): void
    {
        Http::fake([
            'gateway.zibal.ir/v1/request' => Http::response(['result' => 100, 'trackId' => 555]),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => 100, 'amount' => 500000, 'refNumber' => 'R-55', 'cardNumber' => '6219****0000']),
        ]);
        $customer = $this->signIn($this->customer());
        $this->walletRow($customer->wp_user_id, 'credit', 20000);

        $this->postJson('/api/v1/wallet/topup', ['amount' => 5000])
            ->assertStatus(422)->assertJson(['message' => 'حداقل مبلغ افزایش موجودی ۱۰٬۰۰۰ تومان است.']);

        $this->postJson('/api/v1/wallet/topup', ['amount' => 50000])->assertCreated()
            ->assertJsonPath('paymentUrl', 'https://gateway.zibal.ir/start/555');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/request') && $r['amount'] === 500000);

        $this->get('/payments/zibal/callback?trackId=555&success=1&status=2')
            ->assertRedirect('hyperketab://pay/result?ok=1&kind=topup&amount=50000&ref=R-55');
        $this->assertSame(70000, $this->wallet()->balance($customer->wp_user_id));
        $row = $this->wp()->table('wp_woo_wallet_transactions')->orderByDesc('transaction_id')->first();
        $this->assertSame('credit', $row->type);
        $this->assertSame('topup', $row->category);
        $this->assertSame('70000', $this->usermeta($customer->wp_user_id, '_current_woo_wallet_balance'));

        // a repeated callback never credits twice
        $this->get('/payments/zibal/callback?trackId=555&success=1&status=2')->assertRedirectContains('ok=1');
        $this->assertSame(70000, $this->wallet()->balance($customer->wp_user_id));

        $this->getJson('/api/v1/wallet')->assertOk()
            ->assertJsonPath('balance', 70000)
            ->assertJsonPath('transactions.0.amount', 50000)
            ->assertJsonPath('transactions.0.type', 'credit');
    }

    public function test_support_ticket(): void
    {
        $this->signIn($this->customer());
        $this->postJson('/api/v1/support/tickets', ['subject' => 'سلام', 'body' => 'کتاب در کتابخانه نیست.'])
            ->assertCreated()->assertJsonStructure(['id']);
        $this->postJson('/api/v1/support/tickets', ['subject' => 'س', 'body' => 'کوتاه'])->assertStatus(422);
    }
}
