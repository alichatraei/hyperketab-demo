<?php

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Http;

class WebReturnTest extends ApiTestCase
{
    public function test_web_payments_return_to_the_web_app_and_app_payments_to_the_app(): void
    {
        config(['hyperketab.web_return_url' => 'https://app.hyperketab.test/?pay=result']);
        Http::fake([
            'gateway.zibal.ir/v1/request' => Http::sequence()->push(['result' => 100, 'trackId' => 901])->push(['result' => 100, 'trackId' => 902]),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => 100, 'amount' => 200000, 'refNumber' => 'R-9']),
        ]);
        $this->signIn($this->customer());

        $this->postJson('/api/v1/wallet/topup', ['amount' => 20000, 'return_to' => 'web'])->assertCreated();
        $this->get('/payments/zibal/callback?trackId=901&success=1&status=2')
            ->assertRedirect('https://app.hyperketab.test/?pay=result&ok=1&kind=topup&amount=20000&ref=R-9');

        $this->postJson('/api/v1/wallet/topup', ['amount' => 20000])->assertCreated();
        $this->get('/payments/zibal/callback?trackId=902&success=1&status=2')
            ->assertRedirect('hyperketab://pay/result?ok=1&kind=topup&amount=20000&ref=R-9');

        // only the two configured addresses: anything else is refused
        $this->postJson('/api/v1/wallet/topup', ['amount' => 20000, 'return_to' => 'https://evil.example'])->assertStatus(422);
    }
}
