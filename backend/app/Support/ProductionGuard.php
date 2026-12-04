<?php

namespace App\Support;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Production must not run with development / sandbox settings (APP_DEBUG, WC_FAKE, the fake wallet, SMS to the log,
 * Zibal's sandbox merchant): payments would not be real, codes would not be sent, errors would leak traces.
 * In production the app refuses to boot with any of them — unless HK_ALLOW_SANDBOX=true, meant only for a first test
 * on the host: then it boots, logs a warning and both panels show a red «حالت آزمایشی» banner.
 * `config:*` and `key:generate` always run, so the settings can be fixed.
 */
final class ProductionGuard
{
    /** The panels' red banner: says exactly which parts are still in test mode (a real merchant means real money). */
    public static function banner(): string
    {
        $parts = array_values(array_filter([
            config('hyperketab.zibal.merchant') === 'zibal' ? 'پرداخت‌ها واقعی نیستند' : null,
            config('hyperketab.wallet.driver') === 'fake' ? 'کیف پول آزمایشی است' : null,
            config('hyperketab.sms.driver') === 'log' ? 'کد ورود پیامک نمی‌شود (در لاگ سرور است)' : null,
            config('hyperketab.woocommerce.fake') ? 'سفارش‌ها و کدهای تخفیف به ووکامرس وصل نیستند' : null,
            config('app.debug') ? 'حالت دیباگ روشن است' : null,
        ]));

        return 'حالت آزمایشی: '.($parts ? implode('، ', $parts) : 'تنظیمات آزمایشی فعال است');
    }

    /** @return list<string> */
    public static function problems(): array
    {
        return array_values(array_filter([
            config('app.debug') ? 'APP_DEBUG=true (error pages show code and settings; set APP_DEBUG=false)' : null,
            config('hyperketab.woocommerce.fake') ? 'WC_FAKE=true (nothing is sent to WooCommerce; set WC_FAKE=false)' : null,
            config('hyperketab.wallet.driver') === 'fake' ? 'WALLET_DRIVER=fake (not the website\'s TeraWallet; use terawallet_api or terawallet_db)' : null,
            config('hyperketab.sms.driver') === 'log' ? 'SMS_DRIVER=log (login codes are only written to the log; use kavenegar, ippanel or safirak)' : null,
            config('hyperketab.zibal.merchant') === 'zibal' ? 'ZIBAL_MERCHANT=zibal (Zibal sandbox, payments are not real; set the real merchant code)' : null,
        ]));
    }

    /** Called from AppServiceProvider::boot(). */
    public static function check(Application $app): void
    {
        config(['hyperketab.sandbox_active' => false]);
        if (! $app->isProduction() || self::exempt($app)) {
            return;
        }
        $problems = self::problems();
        if ($problems === []) {
            return;
        }
        if (! config('hyperketab.allow_sandbox')) {
            throw new RuntimeException(
                "Hyper Ketab refuses to run in production with sandbox/development settings:\n - ".implode("\n - ", $problems)
                ."\nFix them in .env (then php artisan config:cache), or set HK_ALLOW_SANDBOX=true only for a first test on the host."
            );
        }

        config(['hyperketab.sandbox_active' => true]);
        try {
            if (Cache::add('hk:sandbox-warning', 1, 3600)) {
                Log::warning('Running in production with HK_ALLOW_SANDBOX=true — payments are not real', ['problems' => $problems]);
            }
        } catch (Throwable) {
            Log::warning('Running in production with HK_ALLOW_SANDBOX=true — payments are not real', ['problems' => $problems]);
        }
    }

    public static function sandboxActive(): bool
    {
        return (bool) config('hyperketab.sandbox_active');
    }

    /** artisan config:* / key:generate — needed to fix the settings */
    private static function exempt(Application $app): bool
    {
        if (! $app->runningInConsole()) {
            return false;
        }
        $command = (string) ($_SERVER['argv'][1] ?? '');

        return str_starts_with($command, 'config:') || $command === 'key:generate';
    }
}
