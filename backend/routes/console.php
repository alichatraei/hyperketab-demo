<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// paid app orders the website did not receive at payment time (WooCommerce unreachable), and their coupon usage
// counts when the website database refused the write
\Illuminate\Support\Facades\Schedule::command('hk:push-woo-orders')->everyTenMinutes()->withoutOverlapping();

// the website's products (new ones, prices, stock, BookFix editions, products that left the shop); the website's
// mu-plugin (wordpress/hyperketab-app.php) also reports each change at once through POST /api/v1/hooks/products
\Illuminate\Support\Facades\Schedule::command('hk:import-woo')->everyTenMinutes()->withoutOverlapping();

// the web reader's one-page PDFs for ebooks uploaded or replaced since (App\Services\ReaderPages)
\Illuminate\Support\Facades\Schedule::command('hk:prepare-pages')->everyTenMinutes()->withoutOverlapping();

// Zibal payments whose callback never arrived or failed half-way: verify again and fulfil once
\Illuminate\Support\Facades\Schedule::command('hk:reconcile-payments')->everyTenMinutes()->withoutOverlapping();

// OTP codes are kept 24 hours to count codes sent and wrong guesses per phone (App\Services\OtpService)
\Illuminate\Support\Facades\Schedule::call(fn () => \App\Models\OtpCode::where('created_at', '<', now()->subDay())->delete())
    ->daily()->name('hk:prune-otp-codes');

// drop expired app sign-in tokens
\Illuminate\Support\Facades\Schedule::command('sanctum:prune-expired --hours=24')->daily();

// «پیام‌های گروهی»: due push/SMS campaigns, a time-boxed step each minute (App\Services\Campaigns\Runner)
\Illuminate\Support\Facades\Schedule::command('hk:send-campaigns')->everyMinute()->withoutOverlapping();
