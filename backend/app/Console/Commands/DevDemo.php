<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use App\Services\ReaderCrypto;
use Database\Seeders\Dev\WordPressSchema;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * LOCAL DEVELOPMENT ONLY. Builds a self-contained demo: a sqlite stand-in for the website
 * (connection `wordpress_dev`: one customer with a TeraWallet balance) and a small catalogue in the
 * app database, so the mobile app can be tried end-to-end against this backend without touching
 * hyperketab.com. Set WP_DB_CONNECTION=wordpress_dev and WALLET_DRIVER=terawallet_db in .env first.
 */
class DevDemo extends Command
{
    protected $signature = 'hk:dev-demo
        {--pdf= : a PDF to encrypt as the ebook of every demo book}
        {--phone=09120000000 : mobile number of the demo website customer}
        {--balance=500000 : the demo customer\'s TeraWallet balance (toman)}';

    protected $description = 'Local only: fake website DB + demo catalogue for trying the app end-to-end';

    private const CATEGORIES = [
        ['رمان', 'novel'], ['روانشناسی', 'psy'], ['کودک', 'kids'], ['تاریخ', 'history'],
        ['شعر', 'poetry'], ['کسب‌وکار', 'business'], ['فلسفه', 'philo'], ['علمی', 'science'],
    ];

    /** title, author, publisher, year, pages, category, [ebook, audio, print] prices (0 = none) */
    private const BOOKS = [
        ['بیشعوری', 'خاویر کرمنت', 'نشر نو', 1398, 224, 'روانشناسی', [32000, 48000, 75000]],
        ['سووشون', 'سیمین دانشور', 'خوارزمی', 1349, 394, 'رمان', [89000, 0, 165000]],
        ['شازده کوچولو', 'آنتوان دو سنت‌اگزوپری', 'نگاه', 1323, 96, 'کودک', [25000, 39000, 68000]],
        ['صد سال تنهایی', 'گابریل گارسیا مارکز', 'امیرکبیر', 1346, 448, 'رمان', [79000, 0, 185000]],
        ['عادت‌های اتمی', 'جیمز کلیر', 'نشر نوین', 1398, 320, 'کسب‌وکار', [59000, 69000, 145000]],
        ['دیوان حافظ', 'حافظ شیرازی', 'زوار', 1320, 620, 'شعر', [0, 0, 240000]],
        ['انسان خردمند', 'یووال نوح هراری', 'فرهنگ نشر نو', 1394, 520, 'تاریخ', [99000, 119000, 260000]],
        ['تاریخچه زمان', 'استیون هاوکینگ', 'شرکت سهامی انتشار', 1367, 256, 'علمی', [55000, 0, 120000]],
    ];

    public function handle(ReaderCrypto $crypto): int
    {
        if (! app()->environment('local')) {
            $this->error('hk:dev-demo only runs with APP_ENV=local.');

            return self::FAILURE;
        }
        if (config('hyperketab.wordpress.connection') !== 'wordpress_dev') {
            $this->error('Set WP_DB_CONNECTION=wordpress_dev in .env — this command never writes to the real website database.');

            return self::FAILURE;
        }
        $pdf = $this->option('pdf');
        if ($pdf && ! is_file($pdf)) {
            $this->error("PDF not found: {$pdf}");

            return self::FAILURE;
        }

        // 1) the website stand-in (fresh each run)
        $path = config('database.connections.wordpress_dev.database');
        @unlink($path);
        touch($path);
        DB::purge('wordpress_dev');
        WordPressSchema::create(Schema::connection('wordpress_dev'));
        $wp = DB::connection('wordpress_dev');
        $phone = (string) $this->option('phone');
        $userId = (int) $wp->table('wp_users')->insertGetId([
            'user_login' => $phone, 'user_email' => 'demo@hyperketab.test', 'user_pass' => '',
            'display_name' => 'مشتری نمونه', 'user_registered' => now('UTC'),
        ], 'ID');
        foreach (['wp_capabilities' => serialize(['customer' => true]), 'dina_user_mobile' => $phone, 'billing_phone' => $phone, 'first_name' => 'مشتری نمونه'] as $k => $v) {
            $wp->table('wp_usermeta')->insert(['user_id' => $userId, 'meta_key' => $k, 'meta_value' => $v]);
        }
        app(\App\Contracts\WalletGateway::class)->credit($userId, (int) $this->option('balance'), 'موجودی نمونه (محیط توسعه)');

        // 2) the app catalogue
        Model::unguarded(function () use ($crypto, $pdf) {
            $cats = [];
            foreach (self::CATEGORIES as $i => [$name, $key]) {
                $cats[$name] = Category::updateOrCreate(['icon_key' => $key], ['name' => $name, 'slug' => $key, 'sort' => $i])->id;
            }
            $plain = $pdf ? (string) file_get_contents($pdf) : null;
            foreach (self::BOOKS as $i => [$title, $author, $publisher, $year, $pages, $cat, $prices]) {
                $book = Book::updateOrCreate(['title' => $title], [
                    'slug' => Str::slug($title) ?: 'book-'.($i + 1), 'author' => $author, 'publisher' => $publisher, 'year' => $year,
                    'pages' => $pages, 'category_id' => $cats[$cat], 'tags' => [$cat], 'status' => 'published',
                    'description' => "نسخه نمونه «{$title}» برای آزمایش اپ هایپر کتاب در محیط توسعه.",
                    'rating' => 4.2 + ($i % 7) / 10, 'reviews_count' => 120 + $i * 37, 'sales' => 900 - $i * 60,
                ]);
                foreach (['ebook', 'audio', 'print'] as $k => $type) {
                    if (! $prices[$k]) {
                        continue;
                    }
                    $format = BookFormat::updateOrCreate(['book_id' => $book->id, 'type' => $type], [
                        'price' => $prices[$k], 'is_active' => true,
                        'meta' => ['ebook' => "PDF · {$pages} صفحه", 'audio' => '۳ ساعت', 'print' => 'رقعی · شومیز'][$type],
                        'stock' => $type === 'print' ? 20 : null, 'duration_sec' => $type === 'audio' ? 3 * 3600 : null,
                        'allow_text_mode' => $type === 'ebook',
                    ]);
                    if ($type === 'ebook' && $plain !== null) {
                        $crypto->encryptBytes($format, $plain, 'pdf');
                        $crypto->encryptSampleBytes($format, $plain);
                    }
                }
            }
        });

        // 3) local panel admins (dev only — production admins are made with hk:make-admin)
        foreach (['admin@hyperketab.test' => ['مدیر کل (محلی)', 'super'], 'content@hyperketab.test' => ['مدیر محتوا (محلی)', 'content']] as $email => [$name, $role]) {
            \App\Models\User::updateOrCreate(['email' => $email], ['name' => $name, 'role' => $role, 'is_active' => true, 'password' => bcrypt('password')]);
        }

        $this->info("Website stand-in: customer #{$userId}, mobile {$phone}, wallet ".number_format((int) $this->option('balance')).' toman');
        $this->info('Catalogue: '.Book::count().' books'.($pdf ? ' (ebooks encrypted)' : ' (no ebook files — pass --pdf)'));
        $this->line('Sign in from the app with that mobile number; the OTP code is written to storage/logs/laravel.log (SMS_DRIVER=log).');
        $this->line('Panels: /admin → admin@hyperketab.test, /content → content@hyperketab.test (local password: "password").');

        return self::SUCCESS;
    }
}
