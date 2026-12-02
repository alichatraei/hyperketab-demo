<?php

namespace App\Console\Commands;

use App\Contracts\WalletGateway;
use App\Models\AudioChapter;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use App\Models\Review;
use App\Models\User;
use App\Services\AudioService;
use App\Services\ReaderCrypto;
use App\Services\ReviewService;
use App\Services\WordPress\ProductReviews;
use App\Support\Settings;
use Database\Seeders\Dev\WordPressSchema;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * LOCAL DEVELOPMENT ONLY. Builds a self-contained demo: a sqlite stand-in for the website
 * (connection `wordpress_dev`: one customer with a TeraWallet balance, the demo coupons) and a small
 * catalogue in the app database — audiobooks get 3 short generated WAV chapters and a free sample, every book
 * 2–3 approved reviews (every other book is linked to a stand-in WooCommerce product whose reviews come from the
 * website DB) — and default support settings, so the mobile app can be tried end-to-end against this backend
 * without touching hyperketab.com.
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

    /** demo reviews: name, stars, text — books take 2–3 of them in turn */
    private const REVIEWS = [
        ['سارا محمدی', 5, 'کتاب فوق‌العاده‌ای بود؛ از همان صفحه‌های اول درگیرم کرد و نتوانستم زمین بگذارمش.'],
        ['علی رضایی', 4, 'ترجمه روان و خوش‌خوانی دارد. فقط کاش کیفیت جلد بهتر بود.'],
        ['مریم کاظمی', 5, 'برای بار دوم خواندمش و باز هم نکته‌های تازه‌ای پیدا کردم. پیشنهادش می‌کنم.'],
        ['حسین احمدی', 3, 'شروع کمی کندی دارد، ولی از نیمه به بعد جذاب می‌شود.'],
        ['نرگس طاهری', 4, 'نسخه الکترونیکی‌اش در اپ خیلی راحت خوانده می‌شود. ممنون از هایپر کتاب.'],
        ['رضا موسوی', 5, 'یکی از بهترین کتاب‌هایی که امسال خواندم.'],
    ];

    /** default «تنظیمات اپ» (only set when still empty). The phone is a DEMO number, not a real line. */
    private const SUPPORT = [
        'support.phone' => '021-00000000',
        'support.email' => 'support@hyperketab.com',
        'support.hours' => 'شنبه تا پنجشنبه ۹ تا ۱۸',
    ];

    public function handle(ReaderCrypto $crypto, ReviewService $reviews): int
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
        app(WalletGateway::class)->credit($userId, (int) $this->option('balance'), 'موجودی نمونه (محیط توسعه)');

        // an older website customer: e-mail + password, a billing phone but no SMS-verified mobile
        // (tries «confirm your mobile» after an e-mail sign-in); local password "password"
        $readerId = (int) $wp->table('wp_users')->insertGetId([
            'user_login' => 'reader', 'user_email' => 'reader@hyperketab.test', 'display_name' => 'خواننده قدیمی',
            'user_pass' => '$wp'.password_hash(base64_encode(hash_hmac('sha384', 'password', 'wp-sha384', true)), PASSWORD_BCRYPT),
            'user_registered' => now('UTC'),
        ], 'ID');
        foreach (['wp_capabilities' => serialize(['customer' => true]), 'billing_phone' => '09129990000', 'first_name' => 'خواننده'] as $k => $v) {
            $wp->table('wp_usermeta')->insert(['user_id' => $readerId, 'meta_key' => $k, 'meta_value' => $v]);
        }
        app(WalletGateway::class)->credit($readerId, 250000, 'موجودی قدیمی سایت (محیط توسعه)');
        foreach (WordPressSchema::DEMO_COUPONS as $code => $meta) {
            WordPressSchema::coupon($wp, $code, $meta); // the app counts coupon uses here (usage_count / _used_by)
        }

        // 2) the app catalogue
        $books = [];
        Model::unguarded(function () use ($crypto, $pdf, $wp, &$books) {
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
                    'sales' => 900 - $i * 60,
                    // every other book is "imported" from a stand-in WooCommerce product (its reviews come from the website DB)
                    'wc_product_id' => $i % 2 === 0 ? $this->product($wp, $title) : null,
                ]);
                $books[] = $book;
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

        // 3) reviews (fresh each run; reviews written from the app by the demo customer are kept) + book ratings
        Review::whereIn('book_id', array_map(fn (Book $b) => $b->id, $books))->whereNull('customer_id')->delete();
        $n = 0;
        foreach ($books as $i => $book) {
            // linked books: 2 website reviews + 1 app review; the others: 2 app reviews
            foreach (range(0, $book->wc_product_id ? 2 : 1) as $k) {
                [$name, $stars, $text] = self::REVIEWS[($i + $k * 2) % count(self::REVIEWS)];
                $at = now()->subDays(2 + $i * 3 + $k * 5)->subMinutes(37 * $k);
                if ($book->wc_product_id && $k < 2) {
                    WordPressSchema::review($wp, (int) $book->wc_product_id, $name, $stars, $text, ['comment_date_gmt' => $at->copy()->utc()->format('Y-m-d H:i:s')]);
                } else {
                    $review = new Review(['book_id' => $book->id, 'name' => $name, 'stars' => $stars, 'text' => $text, 'status' => 'approved']);
                    $review->created_at = $review->updated_at = $at;
                    $review->save();
                }
                $n++;
            }
            if ($book->wc_product_id) {
                ProductReviews::forget((int) $book->wc_product_id, ReviewService::LIMIT);
            }
            $reviews->recompute($book);
        }

        // 4) default support settings for «تنظیمات اپ» / GET /app/config (kept if already edited in the panel)
        Settings::setMany(array_filter(self::SUPPORT, fn (string $key) => Settings::get($key) === null, ARRAY_FILTER_USE_KEY));

        // 5) local panel admins (dev only — production admins are made with hk:make-admin)
        foreach (['admin@hyperketab.test' => ['مدیر کل (محلی)', 'super'], 'content@hyperketab.test' => ['مدیر محتوا (محلی)', 'content']] as $email => [$name, $role]) {
            User::updateOrCreate(['email' => $email], ['name' => $name, 'role' => $role, 'is_active' => true, 'password' => bcrypt('password')]);
        }

        $this->info("Website stand-in: customer #{$userId}, mobile {$phone}, wallet ".number_format((int) $this->option('balance')).' toman');
        $this->info('Catalogue: '.Book::count().' books'.($pdf ? ' (ebooks encrypted)' : ' (no ebook files — pass --pdf)'));
        $this->info('Audiobooks: '.BookFormat::where('type', 'audio')->count().' with '.count(self::AUDIO_CHAPTERS).' short WAV chapters + a free sample each; coupons: '.implode(', ', array_map('strtoupper', array_keys(WordPressSchema::DEMO_COUPONS))));
        $this->info("Reviews: {$n} approved (website reviews on the books linked to a stand-in product); support: ".Settings::get('support.phone').' (demo number), '.Settings::get('support.email'));
        $this->line('Sign in from the app with that mobile number; the OTP code is written to storage/logs/laravel.log (SMS_DRIVER=log).');
        $this->line('Older customer without a verified mobile: reader@hyperketab.test / password (250,000 toman wallet).');
        $this->line('Panels: /admin → admin@hyperketab.test, /content → content@hyperketab.test (local password: "password").');

        return self::SUCCESS;
    }

    /** A published WooCommerce product in the website stand-in; returns its post ID. */
    private function product(ConnectionInterface $wp, string $title): int
    {
        return (int) $wp->table('wp_posts')->insertGetId([
            'post_title' => $title, 'post_name' => Str::slug($title) ?: 'product', 'post_type' => 'product', 'post_status' => 'publish',
            'post_date_gmt' => now('UTC'), 'post_content' => '', 'post_excerpt' => '',
        ], 'ID');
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
