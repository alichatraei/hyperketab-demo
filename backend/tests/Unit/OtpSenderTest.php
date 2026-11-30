<?php

namespace Tests\Unit;

use App\Services\Sms\OtpSender;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class OtpSenderTest extends TestCase
{
    public function test_log_driver(): void
    {
        config(['hyperketab.sms.driver' => 'log']);
        Log::shouldReceive('info')->once()->withArgs(fn ($m) => str_contains($m, '09121234567') && str_contains($m, '12345'));
        app(OtpSender::class)->send('09121234567', '12345');
    }

    public function test_kavenegar_lookup(): void
    {
        config(['hyperketab.sms' => ['driver' => 'kavenegar', 'kavenegar_key' => 'KEY123', 'kavenegar_template' => 'hk-otp']]);
        Http::fakeSequence('api.kavenegar.com/*')
            ->push(['return' => ['status' => 200, 'message' => 'تایید شد'], 'entries' => []])
            ->push(['return' => ['status' => 418, 'message' => 'اعتبار کافی نیست']], 418);
        app(OtpSender::class)->send('09121234567', '12345');
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.kavenegar.com/v1/KEY123/verify/lookup.json?')
            && $r['receptor'] === '09121234567' && $r['token'] === '12345' && $r['template'] === 'hk-otp');

        $this->expectException(RuntimeException::class);
        app(OtpSender::class)->send('09121234567', '12345');
    }

    public function test_ippanel_pattern(): void
    {
        config(['hyperketab.sms' => ['driver' => 'ippanel', 'ippanel_key' => 'AK', 'ippanel_pattern' => 'pat1', 'ippanel_from' => '+983000505', 'ippanel_variable' => 'code']]);
        Http::fake(['rest.ippanel.com/*' => Http::response(['status' => 'OK', 'data' => ['bulk_id' => 1]])]);
        app(OtpSender::class)->send('09121234567', '54321');
        Http::assertSent(fn (Request $r) => $r->url() === 'https://rest.ippanel.com/v1/messages/patterns/send'
            && $r->hasHeader('Authorization', 'AccessKey AK')
            && $r['pattern_code'] === 'pat1' && $r['recipient'] === '+989121234567' && $r['values'] === ['code' => '54321']);
    }
}
