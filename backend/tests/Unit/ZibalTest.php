<?php

namespace Tests\Unit;

use App\Services\Payments\Zibal;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ZibalTest extends TestCase
{
    public function test_request_sends_rial_and_returns_the_track_id(): void
    {
        config(['hyperketab.zibal.merchant' => 'zibal']);
        Http::fake(['gateway.zibal.ir/v1/request' => Http::response(['trackId' => 15966442233311, 'result' => 100, 'message' => 'success'])]);
        $z = app(Zibal::class);

        $this->assertTrue($z->isSandbox());
        $track = $z->request(125000, 'https://api.test/cb', 'HK-1', '09121234567');
        $this->assertSame('15966442233311', $track);
        $this->assertSame('https://gateway.zibal.ir/start/15966442233311', $z->startUrl($track));
        Http::assertSent(fn (Request $r) => $r['merchant'] === 'zibal' && $r['amount'] === 1250000 && $r['callbackUrl'] === 'https://api.test/cb' && $r['orderId'] === 'HK-1' && $r['mobile'] === '09121234567');
    }

    public function test_request_failure_throws(): void
    {
        Http::fake(['gateway.zibal.ir/*' => Http::response(['result' => 102, 'message' => 'merchant یافت نشد.'])]);
        $this->expectException(RuntimeException::class);
        app(Zibal::class)->request(1000, 'https://api.test/cb', 'X');
    }

    public function test_verify_results(): void
    {
        Http::fakeSequence('gateway.zibal.ir/v1/verify')
            ->push(['result' => 100, 'amount' => 1250000, 'refNumber' => 123, 'cardNumber' => '62741****44', 'status' => 1])
            ->push(['result' => 201, 'message' => 'قبلا تایید شده'])
            ->push(['result' => 202, 'message' => 'سفارش پرداخت نشده']);
        $z = app(Zibal::class);

        $ok = $z->verify('1');
        $this->assertTrue($ok['paid']);
        $this->assertSame(125000, $ok['amount']);
        $this->assertSame('123', $ok['refNumber']);
        $this->assertTrue($z->verify('1')['paid']);   // already verified earlier
        $this->assertFalse($z->verify('1')['paid']);
    }
}
