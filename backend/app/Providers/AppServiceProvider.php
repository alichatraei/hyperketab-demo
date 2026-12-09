<?php

namespace App\Providers;

use App\Contracts\WalletGateway;
use App\Services\Wallet\FakeWallet;
use App\Services\Wallet\TeraWalletApi;
use App\Services\Wallet\TeraWalletDb;
use App\Support\Phone;
use App\Support\ProductionGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One wallet for site + app (TeraWallet). Real drivers live in App\Services\Wallet.
        $this->app->singleton(WalletGateway::class, function ($app) {
            return match (config('hyperketab.wallet.driver')) {
                'terawallet_api' => $app->make(TeraWalletApi::class),
                'terawallet_db' => $app->make(TeraWalletDb::class),
                default => new FakeWallet,
            };
        });
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // index-safe default string length on older MySQL/MariaDB row formats (utf8mb4 x 191 < 767 bytes)
        Schema::defaultStringLength(191);

        // production refuses sandbox/development settings unless HK_ALLOW_SANDBOX=true (see ProductionGuard)
        ProductionGuard::check($this->app);

        // app API throttling (see routes/api.php)
        RateLimiter::for('api', fn (Request $r) => Limit::perMinute(120)->by('api:'.($r->user()?->getAuthIdentifier() ?? $r->ip())));
        RateLimiter::for('auth', fn (Request $r) => [
            Limit::perMinute(10)->by('auth-ip:'.$r->ip()),
            Limit::perHour(60)->by('auth-ip-h:'.$r->ip()),
        ]);
        RateLimiter::for('otp', fn (Request $r) => [
            Limit::perMinute(3)->by('otp-ip:'.$r->ip()),
            Limit::perHour(20)->by('otp-ip-h:'.$r->ip()),
            Limit::perHour(6)->by('otp-phone:'.(Phone::normalize((string) $r->input('phone')) ?? 'invalid')),
        ]);
        RateLimiter::for('licence', fn (Request $r) => Limit::perMinute(30)->by('lic:'.($r->user()?->getAuthIdentifier() ?? $r->ip())));
        // web reader pages (one request per page): enough for fast page turning, not for pulling a whole library
        RateLimiter::for('reader-pages', fn (Request $r) => [
            Limit::perMinute(90)->by('pages:'.($r->user()?->getAuthIdentifier() ?? $r->ip())),
            Limit::perHour(1500)->by('pages-h:'.($r->user()?->getAuthIdentifier() ?? $r->ip())),
        ]);
        RateLimiter::for('review', fn (Request $r) => Limit::perMinute(5)->by('review:'.($r->user()?->getAuthIdentifier() ?? $r->ip())));
        RateLimiter::for('coupon', fn (Request $r) => Limit::perMinute(10)->by('coupon:'.($r->user()?->getAuthIdentifier() ?? $r->ip())));
        // support tickets: a few new ones per customer, replies at chat speed; attachments by their signed URL
        RateLimiter::for('ticket-open', fn (Request $r) => [
            Limit::perHour(6)->by('ticket-open:'.($r->user()?->getAuthIdentifier() ?? $r->ip())),
            Limit::perDay(15)->by('ticket-open-d:'.($r->user()?->getAuthIdentifier() ?? $r->ip())),
        ]);
        RateLimiter::for('ticket-reply', fn (Request $r) => [
            Limit::perMinute(10)->by('ticket-reply:'.($r->user()?->getAuthIdentifier() ?? $r->ip())),
            Limit::perHour(60)->by('ticket-reply-h:'.($r->user()?->getAuthIdentifier() ?? $r->ip())),
        ]);
        RateLimiter::for('ticket-file', fn (Request $r) => Limit::perMinute(60)->by('ticket-file:'.($r->query('signature') ?: $r->ip())));
        // signed audio streams: players send many Range requests (seek, buffering); keyed by the URL, not the IP (CGNAT)
        RateLimiter::for('audio-file', fn (Request $r) => Limit::perMinute(300)->by('audio:'.($r->query('signature') ?: $r->ip())));
    }
}
