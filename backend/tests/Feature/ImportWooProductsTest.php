<?php

namespace Tests\Feature;

use App\Console\Commands\ImportWooProducts;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\WordPressDatabase;
use Tests\TestCase;

class ImportWooProductsTest extends TestCase
{
    use RefreshDatabase, WordPressDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWordPress();
    }

    private function term(string $taxonomy, string $name, string $slug, int $parent = 0): int
    {
        $termId = $this->wp()->table('wp_terms')->insertGetId(['name' => $name, 'slug' => $slug], 'term_id');

        return (int) $this->wp()->table('wp_term_taxonomy')->insertGetId(['term_id' => $termId, 'taxonomy' => $taxonomy, 'parent' => $parent], 'term_taxonomy_id');
    }

    private function product(string $title, array $meta, array $termTaxIds, string $status = 'publish'): int
    {
        $id = (int) $this->wp()->table('wp_posts')->insertGetId([
            'post_title' => $title, 'post_name' => rawurlencode(str_replace(' ', '-', $title)), 'post_status' => $status, 'post_type' => 'product',
            'post_content' => '<p>رمانی درباره <strong>شیراز</strong>.</p>[gallery ids="1"]', 'post_excerpt' => '',
        ], 'ID');
        foreach ($meta as $k => $v) {
            $this->wp()->table('wp_postmeta')->insert(['post_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
        }
        foreach ($termTaxIds as $tt) {
            $this->wp()->table('wp_term_relationships')->insert(['object_id' => $id, 'term_taxonomy_id' => $tt]);
        }

        return $id;
    }

    private function seedShop(): array
    {
        $simple = $this->term('product_type', 'simple', 'simple');
        $variable = $this->term('product_type', 'variable', 'variable');
        $fiction = $this->term('product_cat', 'ادبیات', rawurlencode('ادبیات'));
        $novel = $this->term('product_cat', 'رمان ایرانی', rawurlencode('رمان-ایرانی'), 1);
        $tag = $this->term('product_tag', 'کلاسیک', 'classic');
        $author = $this->term('pa_book-author', 'سیمین دانشور', 'simin');
        $publisher = $this->term('pa_publisher', 'خوارزمی', 'kharazmi');
        $isbn = $this->term('pa_isbn', '۹۷۸-۹۶۴-۴۸۷-۰۷۸-۹', 'isbn1');
        $pages = $this->term('pa_page-number', '۳۹۴ صفحه', 'p394');
        $ghat = $this->term('pa_ghat', 'رقعی', 'roghei');
        $jeld = $this->term('pa_jeld', 'شومیز', 'shomiz');
        $date = $this->term('pa_shamsi-date', '۱۳۴۹/۰۱/۰۱', 'd1349');
        $thumb = (int) $this->wp()->table('wp_posts')->insertGetId(['post_type' => 'attachment', 'guid' => 'https://hyperketab.com/wp-content/uploads/suvashun.jpg', 'post_title' => 'cover'], 'ID');

        $a = $this->product('سووشون', ['_price' => '150000', '_regular_price' => '180000', '_sale_price' => '150000', '_manage_stock' => 'yes', '_stock' => '7', '_thumbnail_id' => (string) $thumb],
            [$simple, $fiction, $novel, $tag, $author, $publisher, $isbn, $pages, $ghat, $jeld, $date]);
        $b = $this->product('کتاب دوم', ['_price' => '90000', '_regular_price' => '90000', '_stock_status' => 'instock'], [$simple]);
        $this->product('متغیر', ['_price' => '1000'], [$variable]);
        $this->product('پیش‌نویس', ['_price' => '1000'], [$simple], 'draft');

        return [$a, $b];
    }

    public function test_imports_published_simple_products_as_print_books(): void
    {
        [$a, $b] = $this->seedShop();

        $this->artisan('hk:import-woo')->expectsOutputToContain('3 products: 2 created, 0 updated, 1 skipped')->assertSuccessful();

        $book = Book::where('wc_product_id', $a)->firstOrFail();
        $this->assertSame('سووشون', $book->title);
        $this->assertSame('سووشون', $book->slug);
        $this->assertSame('سیمین دانشور', $book->author);
        $this->assertSame('خوارزمی', $book->publisher);
        $this->assertSame('978-964-487-078-9', $book->isbn);
        $this->assertSame(394, $book->pages);
        $this->assertSame(1349, $book->year);
        $this->assertSame(['کلاسیک'], $book->tags);
        $this->assertSame('published', $book->status);
        $this->assertSame('https://hyperketab.com/wp-content/uploads/suvashun.jpg', $book->cover_path);
        $this->assertSame('رمانی درباره شیراز.', $book->description);
        $this->assertSame('رمان ایرانی', $book->category->name);
        $this->assertSame('رمان-ایرانی', $book->category->slug);

        $print = $book->formats()->firstOrFail();
        $this->assertSame(['print', 150000, 180000, 7, 'رقعی · شومیز', $a], [$print->type, $print->price, $print->old_price, $print->stock, $print->meta, (int) $print->wc_product_id]);

        $second = BookFormat::where('wc_product_id', $b)->firstOrFail();
        $this->assertNull($second->old_price);
        $this->assertNull($second->stock);

        // running again updates in place
        $this->wp()->table('wp_postmeta')->where('post_id', $a)->where('meta_key', '_price')->update(['meta_value' => '140000']);
        $this->artisan('hk:import-woo')->expectsOutputToContain('0 created, 2 updated')->assertSuccessful();
        $this->assertSame(2, Book::count());
        $this->assertSame(140000, $book->formats()->first()->price);
        $this->assertSame(1, Category::count()); // the sub-category; its parent «ادبیات» is not used
    }

    public function test_dry_run_and_limit_write_nothing(): void
    {
        $this->seedShop();
        $this->artisan('hk:import-woo', ['--dry-run' => true, '--limit' => 1])->expectsOutputToContain('[dry run] 1 products: 1 created')->assertSuccessful();
        $this->assertSame(0, Book::count());
        $this->assertSame(0, BookFormat::count());
    }

    public function test_covers_use_the_live_upload_path_not_the_attachment_guid(): void
    {
        config(['hyperketab.wordpress.url' => 'https://hyperketab.com']);
        $simple = $this->term('product_type', 'simple', 'simple-2');
        $thumb = (int) $this->wp()->table('wp_posts')->insertGetId(['post_type' => 'attachment', 'guid' => 'https://test.hyperketab.com/wp-content/uploads/2026/11/think-and-grow-rich.webp', 'post_title' => 'cover'], 'ID');
        $this->wp()->table('wp_postmeta')->insert(['post_id' => $thumb, 'meta_key' => '_wp_attached_file', 'meta_value' => '2026/11/بیندیشید و ثروتمند شوید.webp']);
        $this->product('بیندیشید و ثروتمند شوید', ['_price' => '120000', '_regular_price' => '120000', '_thumbnail_id' => (string) $thumb], [$simple]);

        $this->artisan('hk:import-woo')->assertSuccessful();

        $book = Book::where('title', 'بیندیشید و ثروتمند شوید')->firstOrFail();
        $this->assertSame('https://hyperketab.com/wp-content/uploads/2026/11/'.rawurlencode('بیندیشید و ثروتمند شوید.webp'), $book->cover_path);
    }

    public function test_uses_shop_sales_gregorian_year_and_skips_shop_wide_collections(): void
    {
        $simple = $this->term('product_type', 'simple', 'simple-3');
        $all = $this->term('product_cat', 'همه ی کتاب ها', rawurlencode('همه-ی-کتاب-ها'));
        $best = $this->term('product_cat', 'کتاب های پرفروش', 'novel');
        $self = $this->term('product_cat', 'توسعه فردی', 'personal-development');
        $year = $this->term('pa_date', '2019', 'y2019');
        $a = $this->product('عادت‌های اتمی', ['_price' => '200000', '_regular_price' => '200000', 'total_sales' => '42'], [$simple, $all, $best, $self, $year]);
        $b = $this->product('فقط در همه', ['_price' => '100000', '_regular_price' => '100000'], [$simple, $all]);

        $this->artisan('hk:import-woo')->assertSuccessful();

        $book = Book::where('wc_product_id', $a)->firstOrFail();
        $this->assertSame('توسعه فردی', $book->category->name, 'a subject, not «all books» or «best sellers»');
        $this->assertSame(2019, $book->year);
        $this->assertSame(42, $book->sales);
        $this->assertSame('همه ی کتاب ها', Book::where('wc_product_id', $b)->firstOrFail()->category->name, 'a collection when it is the only one');

        // sales never go backwards (app orders count before they reach the shop)
        $book->update(['sales' => 50]);
        $this->artisan('hk:import-woo')->assertSuccessful();
        $this->assertSame(50, $book->fresh()->sales);
    }

    public static function titles(): array
    {
        return [
            ['معرفی و خرید کتاب درمان نشخوار فکری | تکنیک رفع واگویه ذهنی', 'درمان نشخوار فکری', null],
            ['کتاب اوج پرواز رفتار شناسی DISC', 'اوج پرواز رفتار شناسی DISC', null],
            ['کتاب حالت را خوب کن، اثر محمد ثابتی _(با مقدمه‌ی کوین ترودو)', 'حالت را خوب کن', 'محمد ثابتی'],
            ['مدل‌های کسب درامد 100 میلیون دلاری', 'مدل‌های کسب درامد 100 میلیون دلاری', null],
            ['کتاب رژیم لاغری 2-5 - سریع و راحت لاغر شو', 'رژیم لاغری 2-5', null],
            ['درمان چاقی که آنها نمیخواهند بدانید| نسخه لاغری بدون دارو و جراحی!', 'درمان چاقی که آنها نمیخواهند بدانید', null],
            ['کتاب هنر حاضرجوابی و طنازی نوشته پاتریک کینگ | هایپرکتاب', 'هنر حاضرجوابی و طنازی', 'پاتریک کینگ'],
            ['کتاب دلنوشته های دریایی اثر کاپیتان شهرام طالبی حقیقی', 'دلنوشته های دریایی', 'کاپیتان شهرام طالبی حقیقی'],
            ['کتاب درونت چه خبره؟', 'درونت چه خبره؟', null],
            ['کتاب 365 روز بدون تو | از دست دادن، یادآوری و قدرت شروع دوباره', '365 روز بدون تو', null],
            ['کتاب هنر تنبلی - اثر لایبرری مایندست', 'هنر تنبلی', 'لایبرری مایندست'],
            ['پک 6 جلدی کتاب های کوین ترودو', 'پک 6 جلدی کتاب های کوین ترودو', null],
            ['کتاب شازده کوچولو', 'شازده کوچولو', null],
            // left alone: a one-word name after «کتاب», «کتاب‌های …», «اثر» inside a real title
            ['کتاب دوم', 'کتاب دوم', null],
            ['کتاب های ممنوعه جهان', 'کتاب های ممنوعه جهان', null],
            ['قانون اثر پروانه‌ای در زندگی', 'قانون اثر پروانه‌ای در زندگی', null],
            ['کتاب اثر مرکب', 'اثر مرکب', null],
            ['سووشون', 'سووشون', null],
        ];
    }

    #[DataProvider('titles')]
    public function test_cleans_shop_wording_out_of_titles(string $raw, string $title, ?string $author): void
    {
        $this->assertSame([$title, $author], ImportWooProducts::cleanTitle($raw));
    }

    public function test_author_from_the_title_only_when_the_shop_names_none(): void
    {
        $simple = $this->term('product_type', 'simple', 'simple');
        $named = $this->term('pa_book-author', 'لایبرری مایندست', 'mindset');
        $this->product('کتاب هنر تنبلی - اثر لایبرری مایندست', ['_price' => '50000'], [$simple]);
        $this->product('کتاب هنر سکوت، اثر نویسنده اشتباه', ['_price' => '60000'], [$simple, $named]);

        $this->artisan('hk:import-woo')->assertSuccessful();

        $this->assertSame('لایبرری مایندست', Book::where('title', 'هنر تنبلی')->value('author'));
        $this->assertSame('لایبرری مایندست', Book::where('title', 'هنر سکوت')->value('author'));
    }

    public function test_bookfix_editions_are_upcoming_until_their_file_is_uploaded(): void
    {
        $simple = $this->term('product_type', 'simple', 'simple');
        $a = $this->product('اول عاشق خودت باش', ['_price' => '160000', '_regular_price' => '160000',
            '_bookfix_app_audio_price' => '1500000', '_bookfix_app_pdf_price' => '۱۵۰,۰۰۰', '_bookfix_app_summary_price' => ''], [$simple]);
        $b = $this->product('عادت‌های اتمی', ['_price' => '200000', '_bookmulti_pdf_price' => '90000', '_bookfix_app_summary_enabled' => 'no'], [$simple]);

        $this->artisan('hk:import-woo')->assertSuccessful();

        $book = Book::where('wc_product_id', $a)->firstOrFail();
        $formats = $book->formats()->get()->keyBy('type');
        $this->assertSame(['audio', 'ebook', 'print'], $formats->keys()->sort()->values()->all()); // no summary: no price on the site
        $this->assertSame([1500000, true, null], [$formats['audio']->price, $formats['audio']->is_active, $formats['audio']->wc_product_id]);
        $this->assertSame([150000, 'PDF'], [$formats['ebook']->price, $formats['ebook']->meta]);
        $this->assertSame(90000, BookFormat::whereHas('book', fn ($q) => $q->where('wc_product_id', $b))->where('type', 'ebook')->value('price')); // older BookFix price

        // no files yet: only print can be bought; the digital editions are listed as upcoming
        $this->getJson("/api/v1/books/{$book->id}")->assertOk()
            ->assertJsonPath('formats.*.key', ['print'])
            ->assertJsonPath('upcoming', [['key' => 'ebook', 'price' => 150000], ['key' => 'audio', 'price' => 1500000]])
            ->assertJsonPath('wcId', (string) $a);
        $this->getJson('/api/v1/catalog?fmt=ebook')->assertOk()->assertJsonCount(0, 'data');

        // the PDF is uploaded in the admin panel; a summary gets a price; audio is switched off on the site
        $formats['ebook']->forceFill(['file_path' => 'books/1.enc.json'])->save();
        $this->wp()->table('wp_postmeta')->where('post_id', $a)->where('meta_key', '_bookfix_app_summary_price')->update(['meta_value' => '45000']);
        $this->wp()->table('wp_postmeta')->insert(['post_id' => $a, 'meta_key' => '_bookfix_app_audio_enabled', 'meta_value' => 'no']);
        $this->artisan('hk:import-woo')->assertSuccessful();

        $this->getJson("/api/v1/books/{$book->id}")->assertOk()
            ->assertJsonPath('formats.*.key', ['ebook', 'print'])
            ->assertJsonPath('upcoming', [['key' => 'summary', 'price' => 45000]]);
        $this->assertFalse($book->formats()->where('type', 'audio')->value('is_active'));
        $this->assertSame('books/1.enc.json', $book->formats()->where('type', 'ebook')->value('file_path')); // files are never touched
    }

    public function test_a_price_set_only_in_the_admin_panel_is_kept(): void
    {
        $simple = $this->term('product_type', 'simple', 'simple');
        $id = $this->product('سووشون', ['_price' => '150000'], [$simple]);
        $this->artisan('hk:import-woo')->assertSuccessful();
        $book = Book::where('wc_product_id', $id)->firstOrFail();
        BookFormat::create(['book_id' => $book->id, 'type' => 'audio', 'price' => 70000, 'is_active' => true]);

        $this->artisan('hk:import-woo')->assertSuccessful(); // BookFix shows the edition, but has no price for it

        $this->assertSame([70000, true], [$book->formats()->where('type', 'audio')->value('price'), (bool) $book->formats()->where('type', 'audio')->value('is_active')]);
    }

    public function test_books_whose_product_left_the_shop_are_hidden_but_admin_drafts_stay_drafts(): void
    {
        [$a, $b] = $this->seedShop();
        $this->artisan('hk:import-woo')->assertSuccessful();

        $this->wp()->table('wp_posts')->where('ID', $b)->update(['post_status' => 'trash']);
        $this->artisan('hk:import-woo')->expectsOutputToContain('1 skipped, 1 hidden')->assertSuccessful();
        $hidden = Book::where('wc_product_id', $b)->firstOrFail();
        $this->assertSame('draft', $hidden->status);
        $this->assertNotNull($hidden->wc_hidden_at);

        $this->wp()->table('wp_posts')->where('ID', $b)->update(['post_status' => 'publish']);
        Book::where('wc_product_id', $a)->update(['status' => 'draft']); // hidden by an admin
        $this->artisan('hk:import-woo')->expectsOutputToContain('0 hidden')->assertSuccessful();

        $this->assertSame(['published', null], [$hidden->fresh()->status, $hidden->fresh()->wc_hidden_at]);
        $this->assertSame('draft', Book::where('wc_product_id', $a)->value('status'));
    }

    public function test_single_products_from_the_website_hook(): void
    {
        [$a, $b] = $this->seedShop();

        $this->artisan('hk:import-woo', ['--product' => [(string) $a]])->expectsOutputToContain('1 products: 1 created')->assertSuccessful();
        $this->assertSame([$a], Book::pluck('wc_product_id')->map(fn ($v) => (int) $v)->all());

        $this->postJson('/api/v1/hooks/products', ['ids' => [$b, $b]])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame(2, Book::count());

        $this->wp()->table('wp_posts')->where('ID', $a)->update(['post_status' => 'draft']);
        $this->postJson('/api/v1/hooks/products', ['ids' => [$a]])->assertOk();
        $this->assertSame('draft', Book::where('wc_product_id', $a)->value('status'));

        $this->postJson('/api/v1/hooks/products', ['ids' => ['x']])->assertStatus(422);
        $this->postJson('/api/v1/hooks/products', [])->assertStatus(422);
    }

    public function test_bookfix_prices(): void
    {
        $this->assertSame(1500000, ImportWooProducts::bookfixPrice('1,500,000'));
        $this->assertSame(150000, ImportWooProducts::bookfixPrice('۱۵۰٬۰۰۰'));
        $this->assertSame(99000, ImportWooProducts::bookfixPrice('99000.4'));
        $this->assertNull(ImportWooProducts::bookfixPrice(''));
        $this->assertNull(ImportWooProducts::bookfixPrice('0')); // free: not sold in the app
        $this->assertNull(ImportWooProducts::bookfixPrice('قیمت'));
    }
}
