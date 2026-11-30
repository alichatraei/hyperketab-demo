<?php

namespace App\Services\Sms;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sends the login code by SMS. Driver from hyperketab.sms.driver:
 *   log       → writes the code to the Laravel log (development only)
 *   kavenegar → Kavenegar verify/lookup with a template (KAVENEGAR_API_KEY, KAVENEGAR_OTP_TEMPLATE)
 *   ippanel   → IPPanel pattern message (IPPANEL_API_KEY, IPPANEL_OTP_PATTERN, IPPANEL_FROM)
 */
class OtpSender
{
    public function send(string $phone, string $code): void
    {
        $cfg = config('hyperketab.sms');
        match ($cfg['driver'] ?? 'log') {
            'kavenegar' => $this->kavenegar($phone, $code, $cfg),
            'ippanel' => $this->ippanel($phone, $code, $cfg),
            default => Log::info("[sms:log] OTP for {$phone}: {$code}"),
        };
    }

    private function kavenegar(string $phone, string $code, array $cfg): void
    {
        if (empty($cfg['kavenegar_key'])) {
            throw new RuntimeException('KAVENEGAR_API_KEY is not set.');
        }
        $res = Http::acceptJson()->timeout(15)
            ->get('https://api.kavenegar.com/v1/'.$cfg['kavenegar_key'].'/verify/lookup.json', [
                'receptor' => $phone,
                'token' => $code,
                'template' => $cfg['kavenegar_template'],
            ]);
        $status = (int) $res->json('return.status');
        if (! $res->successful() || $status !== 200) {
            throw new RuntimeException('Kavenegar lookup failed: '.($res->json('return.message') ?? $res->status()));
        }
    }

    private function ippanel(string $phone, string $code, array $cfg): void
    {
        if (empty($cfg['ippanel_key']) || empty($cfg['ippanel_pattern'])) {
            throw new RuntimeException('IPPANEL_API_KEY / IPPANEL_OTP_PATTERN are not set.');
        }
        // same call as the official ippanel/php-rest-sdk sendPattern()
        $res = Http::acceptJson()->asJson()->timeout(15)
            ->withHeaders(['Authorization' => 'AccessKey '.$cfg['ippanel_key']])
            ->post('https://rest.ippanel.com/v1/messages/patterns/send', [
                'pattern_code' => $cfg['ippanel_pattern'],
                'originator' => $cfg['ippanel_from'],
                'recipient' => '+98'.substr($phone, 1),
                'values' => [($cfg['ippanel_variable'] ?? 'code') => $code],
            ]);
        if (! $res->successful() || ($res->json('status') && $res->json('status') !== 'OK')) {
            throw new RuntimeException('IPPanel pattern send failed: '.$res->body());
        }
    }
}
