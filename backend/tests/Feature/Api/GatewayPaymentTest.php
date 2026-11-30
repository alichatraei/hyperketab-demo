<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class GatewayPaymentTest extends ApiTestCase
{
    private function fakeZibal(int $verifyResult = 100, int $amountRial = 800000): void
    {
        Http::fake([
            'gateway.zibal.ir/v1/request' => Http::response(['result' => 100, 'trackId' => 3714061657, 'message' => 'success']),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => $verifyResult, 'amount' => $amountRial, 'refNumber' => 'REF-9988', 'cardNumber' => '603799******1234', 'status' => 1, 'message' => 'success']),
        ]);
    }

    private function verifyCalls(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/v1/verify'))->count();
    }

    public function test_gateway_order_pays_through_zibal_once(): void
    {
        $this->fakeZibal();
        $customer = $this->signIn($this->customer());
        $ebook = $this->book(['ebook' => 30000]);
        $audio = $this->book(['audio' => 50000]);

        $res = $this->postJson('/api/v1/orders', ['items' => [
            ['book_id' => $ebook->id, 'format' => 'ebook'], ['book_id' => $audio->id, 'format' => 'audio'],
        ], 'pay' => 'gateway'])->assertCreated()
            ->assertJsonPath('paymentUrl', 'https://gateway.zibal.ir/start/3714061657')
            ->assertJsonPath('order.status', 'pending');
        $number = $res->json('orderId');

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/request')
            && $r['merchant'] === 'zibal' && $r['amount'] === 800000 // toman × 10
            && $r['orderId'] === $number && $r['callbackUrl'] === route('payments.zibal.callback'));
        $this->assertFalse($customer->owns($ebook->id, 'ebook'));

        $this->get('/payments/zibal/callback?trackId=3714061657&success=1&status=2&orderId='.$number)
            ->assertRedirect("hyperketab://pay/result?ok=1&kind=order&order={$number}&amount=80000&ref=REF-9988");

        $order = Order::where('number', $number)->first();
        $this->assertSame('delivered', $order->status);
        $this->assertNotNull($order->paid_at);
        $this->assertNotNull($order->wc_order_id);
        $this->assertTrue($customer->owns($ebook->id, 'ebook'));
        $this->assertTrue($customer->owns($audio->id, 'audio'));
        $payment = Payment::first();
        $this->assertSame('paid', $payment->status);
        $this->assertSame('REF-9988', $payment->ref_number);
        $this->assertSame(1, $this->verifyCalls());

        // the second callback (refresh / back button) changes nothing and does not verify again
        $paidAt = $order->paid_at;
        $this->get('/payments/zibal/callback?trackId=3714061657&success=1&status=2')
            ->assertRedirect("hyperketab://pay/result?ok=1&kind=order&order={$number}&amount=80000&ref=REF-9988");
        $this->assertSame(1, $this->verifyCalls());
        $this->assertEquals($paidAt, $order->fresh()->paid_at);
        $this->assertSame(2, $customer->entitlements()->count());
    }

    public function test_cancelled_payment_fails_the_order(): void
    {
        $this->fakeZibal();
        $this->signIn($this->customer());
        $book = $this->book(['ebook' => 30000]);
        $number = $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'gateway'])->json('orderId');

        $this->get('/payments/zibal/callback?trackId=3714061657&success=0&status=3')
            ->assertRedirect("hyperketab://pay/result?ok=0&kind=order&order={$number}&amount=30000");
        $this->assertSame('failed', Order::first()->status);
        $this->assertSame(0, $this->verifyCalls());
        $this->get('/payments/zibal/callback?trackId=unknown&success=1')->assertRedirect('hyperketab://pay/result?ok=0');
    }

    public function test_unverified_or_wrong_amount_is_not_fulfilled(): void
    {
        $this->fakeZibal(verifyResult: 100, amountRial: 10);
        $customer = $this->signIn($this->customer());
        $book = $this->book(['ebook' => 30000]);
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'pay' => 'gateway'])->assertCreated();

        $this->get('/payments/zibal/callback?trackId=3714061657&success=1&status=2')->assertRedirectContains('ok=0');
        $this->assertFalse($customer->owns($book->id, 'ebook'));
        $this->assertSame('failed', Payment::first()->status);
    }
}
