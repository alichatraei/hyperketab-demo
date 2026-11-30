<?php

namespace App\Console\Commands;

use App\Models\AudioChapter;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use App\Services\AudioService;
use App\Services\ReaderCrypto;
use Database\Seeders\Dev\WordPressSchema;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * LOCAL DEVELOPMENT ONLY. Builds a self-contained demo: a sqlite stand-in for the website
 * (connection `wordpress_dev`: one customer with a TeraWallet balance, the demo coupons) and a small
 * catalogue in the app database — audiobooks get 3 short generated WAV chapters and a free sample —
 * so the mobile app can be tried end-to-end against this backend without touching hyperketab.com.
 * Set WP_DB_CONNECTION=wordpress_dev and WALLET_DRIVER=terawallet_db in .env first.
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

    /** demo audiobooks: chapter titles + beep pitch (Hz); each chapter is AUDIO_CHAPTER_SEC long */
    private const AUDIO_CHAPTERS = [['فصل اول: آغاز', 523], ['فصل دوم: راه', 659], ['فصل سوم: پایان', 784]];

    private const AUDIO_CHAPTER_SEC = 20;

    private const AUDIO_SAMPLE_SEC = 10;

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
        foreach (WordPressSchema::DEMO_COUPONS as $code => $meta) {
            WordPressSchema::coupon($wp, $code, $meta); // the app counts coupon uses here (usage_count / _used_by)
        }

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
                        'meta' => ['ebook' => "PDF · {$pages} صفحه", 'audio' => 'WAV · ۳ فصل آزمایشی', 'print' => 'رقعی · شومیز'][$type],
                        'stock' => $type === 'print' ? 20 : null,
                        'duration_sec' => $type === 'audio' ? count(self::AUDIO_CHAPTERS) * self::AUDIO_CHAPTER_SEC : null,
                        'sample_sec' => $type === 'audio' ? self::AUDIO_SAMPLE_SEC : 300,
                        'allow_text_mode' => $type === 'ebook',
                    ]);
                    if ($type === 'ebook' && $plain !== null) {
                        $crypto->encryptBytes($format, $plain, 'pdf');
                        $crypto->encryptSampleBytes($format, $plain);
                    }
                    if ($type === 'audio') {
                        $this->audioFiles($format);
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
        $this->info('Audiobooks: '.BookFormat::where('type', 'audio')->count().' with '.count(self::AUDIO_CHAPTERS).' short WAV chapters + a free sample each; coupons: '.implode(', ', array_map('strtoupper', array_keys(WordPressSchema::DEMO_COUPONS))));
        $this->line('Sign in from the app with that mobile number; the OTP code is written to storage/logs/laravel.log (SMS_DRIVER=log).');
        $this->line('Panels: /admin → admin@hyperketab.test, /content → content@hyperketab.test (local password: "password").');

        return self::SUCCESS;
    }

    /** 3 chapters + a free sample on the private disk (fresh each run), like the content panel stores them. */
    private function audioFiles(BookFormat $format): void
    {
        $disk = AudioService::disk();
        $disk->deleteDirectory('audio/'.$format->book_id);
        AudioChapter::where('book_format_id', $format->id)->delete();
        foreach (self::AUDIO_CHAPTERS as $i => [$title, $hz]) {
            $path = 'audio/'.$format->book_id.'/'.$format->id.'/chapter-'.($i + 1).'.wav';
            $disk->put($path, self::wav(self::AUDIO_CHAPTER_SEC, $hz));
            $format->chapters()->create(['sort' => $i + 1, 'title' => $title, 'duration_sec' => self::AUDIO_CHAPTER_SEC, 'file_path' => $path]);
        }
        $sample = 'audio/'.$format->book_id.'/sample.wav';
        $disk->put($sample, self::wav(self::AUDIO_SAMPLE_SEC, 440));
        $format->forceFill(['sample_path' => $sample, 'sample_key' => null])->save();
    }

    /** A small valid WAV (8 kHz, mono, 16-bit PCM): a soft 150 ms beep every second, so playback and seeking can be heard. */
    private static function wav(int $seconds, int $hz): string
    {
        $rate = 8000;
        $beep = (int) ($rate * 0.15);
        $fade = (int) ($rate * 0.01);
        $samples = [];
        for ($i = 0; $i < $seconds * $rate; $i++) {
            $t = $i % $rate;
            $v = $t < $beep ? (int) round(sin(2 * M_PI * $hz * $i / $rate) * 5000 * min(1, $t / $fade, ($beep - $t) / $fade)) : 0;
            $samples[] = pack('v', $v & 0xFFFF);
        }
        $data = implode('', $samples);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16)
            .'data'.pack('V', strlen($data)).$data;
    }
}
