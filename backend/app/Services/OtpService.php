<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\OtpCode;
use App\Services\Sms\OtpSender;
use App\Support\Digits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** One-time login codes by SMS: stored hashed, short-lived, limited attempts. */
class OtpService
{
    public function __construct(private readonly OtpSender $sender) {}

    /** @return int seconds the code stays valid */
    public function issue(string $phone): int
    {
        $cfg = config('hyperketab.otp');
        $last = OtpCode::where('phone', $phone)->latest('id')->first();
        if ($last && $last->expires_at->isFuture() && $last->created_at->gt(now()->subSeconds($cfg['resend_after'] ?? 60))) {
            $wait = (int) ceil(($cfg['resend_after'] ?? 60) - $last->created_at->diffInSeconds(now()));
            throw new ApiException('کد قبلی هنوز معتبر است. '.Digits::persian(max(1, $wait)).' ثانیه دیگر دوباره درخواست کنید.', 429);
        }

        $length = (int) $cfg['length'];
        $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
        DB::transaction(function () use ($phone, $code, $cfg) {
            OtpCode::where('phone', $phone)->delete();
            OtpCode::create(['phone' => $phone, 'code_hash' => $this->hash($phone, $code), 'attempts' => 0, 'expires_at' => now()->addSeconds($cfg['ttl'])]);
        });

        try {
            $this->sender->send($phone, $code);
        } catch (Throwable $e) {
            Log::error('OTP SMS failed', ['phone' => $phone, 'error' => $e->getMessage()]);
            OtpCode::where('phone', $phone)->delete();
            throw new ApiException('ارسال پیامک ممکن نشد. چند لحظه بعد دوباره تلاش کنید.', 502);
        }

        return (int) $cfg['ttl'];
    }

    /** Throws ApiException (Persian) when the code is wrong, expired or tried too often. */
    public function verify(string $phone, string $code): void
    {
        $code = Digits::latin(trim($code));
        $max = (int) config('hyperketab.otp.max_attempts');

        $error = DB::transaction(function () use ($phone, $code, $max) {
            $otp = OtpCode::where('phone', $phone)->latest('id')->lockForUpdate()->first();
            if (! $otp || $otp->expires_at->isPast()) {
                $otp?->delete();

                return ['کد تایید منقضی شده است. دوباره کد بگیرید.', 422];
            }
            if ($otp->attempts >= $max) {
                $otp->delete();

                return ['تعداد تلاش‌های ناموفق زیاد بود. دوباره کد بگیرید.', 429];
            }
            if (! hash_equals($otp->code_hash, $this->hash($phone, $code))) {
                $otp->increment('attempts');
                if ($otp->attempts >= $max) {
                    $otp->delete();

                    return ['تعداد تلاش‌های ناموفق زیاد بود. دوباره کد بگیرید.', 429];
                }

                return ['کد واردشده اشتباه است.', 422];
            }
            $otp->delete();

            return null;
        });

        if ($error) {
            throw new ApiException($error[0], $error[1]);
        }
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, (string) config('app.key'));
    }
}
