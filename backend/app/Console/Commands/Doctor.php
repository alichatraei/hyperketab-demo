<?php

namespace App\Console\Commands;

use App\Services\Push\Fcm;
use App\Services\Push\WebPushCrypto;
use App\Services\Sms\BulkSms;
use App\Services\Sms\OtpSender;
use App\Services\WooCommerce\Client as WooCommerce;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * One-shot health check of every connection the app needs on the host. Read-only, except one *unpaid*
 * Zibal payment request (it opens a session nobody pays — the only way to know Zibal accepts this server).
 * Never prints keys or passwords.
 *
 *   cd …/hkapi; /usr/local/php-8.3/bin/php artisan.php hk:doctor >> storage/logs/cron.log 2>&1
 */
class Doctor extends Command
{
    protected $signature = 'hk:doctor {--no-zibal : skip the Zibal payment-request check}';

    protected $description = 'Check the app database, website database, WooCommerce, TeraWallet, Zibal, SMS, push and server settings';

    private int $fails = 0;

    public function handle(WooCommerce $woo): int
    {
        $this->line('Hyper Ketab doctor — '.now()->toDateTimeString().' — '.config('app.url'));

        $this->section('Server');
        $this->check(version_compare(PHP_VERSION, '8.2', '>='), 'PHP '.PHP_VERSION);
        foreach (['pdo_mysql', 'mbstring', 'openssl', 'intl', 'fileinfo', 'curl', 'gd', 'zip'] as $ext) {
            $this->check(extension_loaded($ext), "extension {$ext}");
        }
        $this->check(! config('app.debug'), 'APP_DEBUG is off');
        $this->check(app()->isProduction(), 'APP_ENV=production', warn: true);
        $this->check(is_writable(storage_path('logs')) && is_writable(storage_path('framework/cache')), 'storage is writable');
        $this->check(is_link(public_path('storage')) || is_dir(public_path('storage')), 'public storage link (covers)', warn: true);
        $this->check(function_exists('proc_open'), 'proc_open (needed only by schedule:run — use the separate cron jobs instead)', warn: true);

        $this->section('App database');
        try {
            DB::connection()->getPdo();
            $this->check(true, 'connected to '.DB::connection()->getDatabaseName());
            $this->check(Schema::hasTable('settings') && Schema::hasTable('reviews'), 'all migrations ran');
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $engine = DB::selectOne("SELECT ENGINE AS e FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders'");
                $this->check(($engine->e ?? '') === 'InnoDB', 'tables use InnoDB (transactions for the wallet) — '.($engine->e ?? '?'));
            }
            $this->info('   books: '.DB::table('books')->count().' · customers: '.DB::table('customers')->count().' · orders: '.DB::table('orders')->count().' · panel users: '.DB::table('users')->count());
        } catch (Throwable $e) {
            $this->check(false, 'app database: '.$this->short($e));
        }

        $this->section('Website database (WordPress)');
        $wp = DB::connection(config('hyperketab.wordpress.connection'));
        $p = (string) config('hyperketab.wordpress.prefix');
        try {
            $users = $wp->table($p.'users')->count();
            $this->check(true, "connected, {$users} website users");
            $this->check(Schema::connection($wp->getName())->hasTable($p.'woo_wallet_transactions'), 'TeraWallet table '.$p.'woo_wallet_transactions');
            $this->check((int) $wp->table($p.'posts')->where('post_type', 'product')->where('post_status', 'publish')->count() > 0, 'WooCommerce products visible');
            $phones = $wp->table($p.'usermeta')->whereIn('meta_key', (array) config('hyperketab.wordpress.verified_phone_meta_keys', ['dina_user_mobile']))->count();
            $this->info("   customers with a verified login mobile: {$phones}");
        } catch (Throwable $e) {
            $this->check(false, 'website database: '.$this->short($e));
        }

        $this->section('WooCommerce REST API');
        if ($woo->fake()) {
            $this->check(false, 'WC_FAKE=true — orders, coupons and new customers do not reach the shop', warn: true);
        } else {
            $this->line('   auth: '.config('hyperketab.woocommerce.auth').' · '.rtrim((string) config('hyperketab.wordpress.url'), '/').'/wp-json/wc/v3/');
            foreach ($woo->ping() as $what => $r) {
                $hint = $r['status'] === 401 ? ' — keys wrong, or the host strips the Authorization header: try WC_AUTH=query' : '';
                $this->check($r['ok'], "read {$what}: HTTP {$r['status']}".($r['total'] !== null ? " ({$r['total']})" : '').($r['ok'] ? '' : " {$r['message']}{$hint}"));
            }
        }

        $this->section('Wallet (TeraWallet)');
        $driver = (string) config('hyperketab.wallet.driver');
        $this->check($driver !== 'fake', "driver: {$driver}");

        $this->section('Zibal');
        $merchant = (string) config('hyperketab.zibal.merchant');
        $this->check($merchant !== 'zibal', $merchant === 'zibal' ? 'sandbox merchant (payments are not real)' : 'real merchant code is set', warn: true);
        if (! $this->option('no-zibal')) {
            try {
                $res = Http::acceptJson()->asJson()->timeout(20)->post('https://gateway.zibal.ir/v1/request', [
                    'merchant' => $merchant,
                    'amount' => 10000, // rial; nobody pays it
                    'callbackUrl' => route('payments.zibal.callback'),
                    'description' => 'hk:doctor connection check (not paid)',
                ]);
                $result = (int) $res->json('result');
                $this->check($result === 100, 'payment request accepted'.($result === 100 ? '' : " — result {$result}: ".$res->json('message')));
            } catch (Throwable $e) {
                $this->check(false, 'Zibal unreachable: '.$this->short($e));
            }
        }
        $this->info('   callback: '.route('payments.zibal.callback'));
        $this->info('   return to app: '.config('hyperketab.app_return_url').' · to web: '.(config('hyperketab.web_return_url') ?: '(not set)'));

        $this->section('SMS (login codes)');
        $sms = (string) config('hyperketab.sms.driver');
        $keys = ['kavenegar' => 'kavenegar_key', 'ippanel' => 'ippanel_key', 'safirak' => 'safirak_token'];
        $this->check($sms !== 'log', "driver: {$sms}".($sms === 'log' ? ' — codes are written to the log, not sent' : ''), warn: true);
        if (isset($keys[$sms])) {
            $this->check((string) config('hyperketab.sms.'.$keys[$sms]) !== '', "{$sms} API key is set");
        }
        if ($sms === 'safirak') {
            $cfg = config('hyperketab.sms');
            $this->check((string) $cfg['safirak_pattern'] !== '' && (string) $cfg['safirak_from'] !== '',
                'pattern '.($cfg['safirak_pattern'] ?: '(SAFIRAK_OTP_PATTERN not set)').' from line '.($cfg['safirak_from'] ?: '(SAFIRAK_FROM not set)'));
            if ((string) $cfg['safirak_token'] !== '') {
                try { // the credit call checks the token without sending an SMS
                    $res = OtpSender::safirakRequest($cfg, 'my/credit');
                    $ok = (int) ($res->json('return.status') ?? $res->json('status')) === 200;
                    $this->check($ok, $ok ? 'token accepted — credit '.number_format((float) $res->json('data.credit')).' rial'
                        : 'token rejected: '.($res->json('return.message') ?? $res->json('message') ?? $res->status()));
                } catch (Throwable $e) {
                    $this->check(false, 'Safirak unreachable: '.$this->short($e));
                }
            }
        }

        $this->pushChecks();

        $this->newLine();
        $this->line($this->fails ? "✗ {$this->fails} problem(s) above." : '✓ All required checks passed.');

        return self::SUCCESS;
    }

    /** «پیام‌های گروهی»: FCM (Android app), Web Push (PWA) and the campaign SMS line. Sends nothing. */
    private function pushChecks(): void
    {
        $this->section('Push notifications & campaign SMS («پیام‌های گروهی»)');

        $path = (string) config('hyperketab.push.fcm_credentials');
        if ($path === '') {
            $this->check(false, 'FCM_CREDENTIALS not set — the Android app gets no pushes (the in-app bell still works)', warn: true);
        } else {
            $fcm = app(Fcm::class);
            try {
                $c = $fcm->credentials();
                $this->check(true, 'FCM service account '.$c['client_email'].' · project '.$c['project_id']);
                $real = (string) realpath($path);
                $this->check(! str_contains($real, 'public_html') && ! str_starts_with($real, public_path()), 'the service-account file is outside the web folders');
                $token = $fcm->accessToken();
                $this->check(true, 'Google accepted the service account (OAuth token)');
                // a made-up token: FCM answers INVALID_ARGUMENT, which proves this server may reach FCM and send for the project
                $res = Http::withToken($token)->acceptJson()->timeout(15)
                    ->post($fcm->url(), Fcm::message('hk-doctor-not-a-device', 'hk', 'doctor', [], validateOnly: true));
                $ok = $res->successful() || ($res->status() === 400 && $res->json('error.status') === 'INVALID_ARGUMENT');
                $this->check($ok, $ok ? 'FCM reachable from this server (dry run, nothing sent)'
                    : 'FCM dry run refused: HTTP '.$res->status().' '.mb_substr((string) ($res->json('error.message') ?? $res->body()), 0, 160)
                        .($res->status() === 403 ? ' — Google may refuse this server\'s address: set FCM_ENDPOINT / FCM_OAUTH_URL to a relay' : ''));
            } catch (Throwable $e) {
                $this->check(false, 'FCM: '.$this->short($e));
            }
        }

        $public = (string) config('hyperketab.push.vapid_public');
        $private = (string) config('hyperketab.push.vapid_private');
        if ($public === '' || $private === '') {
            $this->check(false, 'VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY not set — the web app gets no pushes (create them with hk:vapid-keys on your computer)', warn: true);
        } else {
            $this->check(WebPushCrypto::vapidKeysMatch($public, $private), 'VAPID key pair is valid (subject '.config('hyperketab.push.vapid_subject').')');
            try { // any HTTP answer means the iPhone push service is reachable
                Http::timeout(10)->get('https://web.push.apple.com/');
                $this->check(true, 'Apple Web Push service reachable (iPhone web app)');
            } catch (Throwable $e) {
                $this->check(false, 'Apple Web Push service unreachable: '.$this->short($e), warn: true);
            }
        }

        $line = (string) config('hyperketab.campaigns.sms_from');
        $this->check($line !== '', $line !== '' ? 'campaign SMS line '.$line : 'SAFIRAK_BULK_FROM not set — campaigns can send push only', warn: true);
        if ($line !== '' && $line === (string) config('hyperketab.sms.safirak_from')) {
            $this->check(false, 'the campaign line is the login-code service line: use an advertising line for campaign SMS', warn: true);
        }
        [$from, $to] = BulkSms::hours();
        $this->info('   SMS cap per campaign: '.config('hyperketab.campaigns.sms_max').' numbers · sent between '.$from.':00 and '.$to.':00 Tehran time');
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("== {$title}");
    }

    private function check(bool $ok, string $label, bool $warn = false): void
    {
        if ($ok) {
            $this->line("  ✓ {$label}");

            return;
        }
        if ($warn) {
            $this->line("  ! {$label}");

            return;
        }
        $this->fails++;
        $this->line("  ✗ {$label}");
    }

    private function short(Throwable $e): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 220);
    }
}
