<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\OtpCode;
use App\Services\Sms\OtpSender;
use App\Support\Digits;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One-time login codes by SMS: stored hashed, short-lived, limited attempts (hyperketab.otp):
 * 4 digits (5 for app versions whose code screen has 5 fixed boxes), 3 wrong guesses per code, 8 codes per phone in 24 hours, and a phone with
 * 15 wrong guesses in 24 hours is locked for 24 hours. Codes are kept for 24 hours so these can be counted; only the
 * newest code of a phone is valid.
 */
class OtpService
{
    public function __construct(private readonly OtpSender $sender) {}

    /**
     * Digits for a code requested by this app: apps that read the length from the reply send `any_length`;
     * older Android builds don't and have 5 fixed boxes.
     */
    public static function lengthFor(Request $request): int
    {
        return $request->boolean('any_length') ? (int) config('hyperketab.otp.length') : (int) config('hyperketab.otp.legacy_length', 5);
    }

    /** @return int seconds the code stays valid */
    public function issue(string $phone, ?int $length = null): int
    {
        $cfg = config('hyperketab.otp');
        OtpCode::where('phone', $phone)->where('created_at', '<', now()->subDay())->delete();
        $this->ensureNotLocked($phone);

        $last = OtpCode::where('phone', $phone)->latest('id')->first();
        if ($last && ! $last->used_at && $last->expires_at->isFuture() && $last->created_at->gt(now()->subSeconds($cfg['resend_after'] ?? 60))) {
            $wait = (int) ceil(($cfg['resend_after'] ?? 60) - $last->created_at->diffInSeconds(now()));
            throw new ApiException('کد قبلی هنوز معتبر است. '.Digits::persian(max(1, $wait)).' ثانیه دیگر دوباره درخواست کنید.', 429);
        }
        if (OtpCode::where('phone', $phone)->where('created_at', '>=', now()->subDay())->count() >= (int) ($cfg['max_codes_per_day'] ?? 8)) {
            throw new ApiException('برای این شماره امروز کد زیادی فرستاده شده است. فردا دوباره تلاش کنید یا با ایمیل و رمز عبور وارد شوید.', 429, ['code' => 'otp_daily_limit']);
        }

        $length = max(4, min(6, $length ?? (int) $cfg['length']));
        $code = str_pad((string) random_int(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
        $otp = OtpCode::create(['phone' => $phone, 'code_hash' => $this->hash($phone, $code), 'attempts' => 0, 'expires_at' => now()->addSeconds($cfg['ttl'])]);

        try {
            $this->sender->send($phone, $code);
        } catch (Throwable $e) {
            Log::error('OTP SMS failed', ['phone' => $phone, 'error' => $e->getMessage()]);
            $otp->delete();
            throw new ApiException('ارسال پیامک ممکن نشد. چند لحظه بعد دوباره تلاش کنید.', 502);
        }

        return (int) $cfg['ttl'];
    }

    /** Throws ApiException (Persian) when the code is wrong, expired, tried too often or the phone is locked. */
    public function verify(string $phone, string $code): void
    {
        $code = Digits::latin(trim($code));
        $max = (int) config('hyperketab.otp.max_attempts');
        $this->ensureNotLocked($phone);

        $error = DB::transaction(function () use ($phone, $code, $max) {
            $otp = OtpCode::where('phone', $phone)->latest('id')->lockForUpdate()->first();
            if (! $otp || $otp->used_at || $otp->expires_at->isPast()) {
                return ['کد تایید منقضی شده است. دوباره کد بگیرید.', 422];
            }
            if ($otp->attempts >= $max) {
                return ['تعداد تلاش‌های ناموفق زیاد بود. دوباره کد بگیرید.', 429];
            }
            if (! hash_equals($otp->code_hash, $this->hash($phone, $code))) {
                $otp->increment('attempts');
                if ($this->lockIfTooManyFailures($phone)) {
                    return [$this->lockedMessage(), 429, ['code' => 'otp_locked']];
                }
                if ($otp->attempts >= $max) {
                    return ['تعداد تلاش‌های ناموفق زیاد بود. دوباره کد بگیرید.', 429];
                }

                return ['کد واردشده اشتباه است.', 422];
            }
            $otp->update(['used_at' => now()]);

            return null;
        });

        if ($error) {
            throw new ApiException($error[0], $error[1], $error[2] ?? []);
        }
    }

    private function ensureNotLocked(string $phone): void
    {
        $failures = fn () => (int) OtpCode::where('phone', $phone)->where('created_at', '>=', now()->subDay())->sum('attempts');
        if (Cache::has($this->lockKey($phone)) || $failures() >= (int) config('hyperketab.otp.lock_failures', 15)) {
            throw new ApiException($this->lockedMessage(), 429, ['code' => 'otp_locked']);
        }
    }

    /** 15 wrong guesses in 24 hours → the phone is locked for 24 hours (from now). */
    private function lockIfTooManyFailures(string $phone): bool
    {
        $failures = (int) OtpCode::where('phone', $phone)->where('created_at', '>=', now()->subDay())->sum('attempts');
        if ($failures < (int) config('hyperketab.otp.lock_failures', 15)) {
            return false;
        }
        Cache::put($this->lockKey($phone), now()->timestamp, now()->addHours((int) config('hyperketab.otp.lock_hours', 24)));
        Log::warning('OTP: phone locked after too many wrong codes', ['phone' => $phone, 'failures' => $failures]);

        return true;
    }

    private function lockKey(string $phone): string
    {
        return 'hk:otp-lock:'.$phone;
    }

    private function lockedMessage(): string
    {
        return 'به دلیل تلاش‌های ناموفق زیاد، ورود با این شماره تا ۲۴ ساعت ممکن نیست. با ایمیل و رمز عبور وارد شوید یا با پشتیبانی تماس بگیرید.';
    }

    private function hash(string $phone, string $code): string
    {
        return hash_hmac('sha256', $phone.'|'.$code, (string) config('app.key'));
    }
}
