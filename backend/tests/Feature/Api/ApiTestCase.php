<?php

namespace Tests\Feature\Api;

use App\Contracts\WalletGateway;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use App\Models\Customer;
use App\Services\Sms\OtpSender;
use App\Services\Wallet\TeraWalletDb;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\WordPressDatabase;
use Tests\TestCase;

/**
 * API tests run against an sqlite "website" (WordPress tables) with the real TeraWallet DB driver,
 * WooCommerce in fake mode, SMS captured in memory and a fake private disk.
 */
abstract class ApiTestCase extends TestCase
{
    use RefreshDatabase, WordPressDatabase;

    /** @var OtpSender&object{sent: array<string,string>} */
    protected OtpSender $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWordPress();
        config([
            'hyperketab.wallet.driver' => 'terawallet_db',
            'hyperketab.woocommerce.fake' => true,
            'hyperketab.zibal.merchant' => 'zibal',
            'hyperketab.zibal.callback' => null,
            'hyperketab.app_return_url' => 'hyperketab://pay/result',
            'hyperketab.reader.disk' => 'local',
            'hyperketab.sms.driver' => 'log',
        ]);
        $this->app->forgetInstance(WalletGateway::class);
        Storage::fake('local');

        $this->sms = new class extends OtpSender
        {
            public array $sent = [];

            public function send(string $phone, string $code): void
            {
                $this->sent[$phone] = $code;
            }
        };
        $this->app->instance(OtpSender::class, $this->sms);
    }

    /** An app customer linked to a new WordPress user. */
    protected function customer(string $phone = '09121234567', ?string $email = null): Customer
    {
        $email ??= 'c'.random_int(1000, 99999).'@example.com';
        $wpId = $this->wpUser(['user_email' => $email, 'display_name' => 'کیان رضایی'], ['billing_phone' => $phone, 'first_name' => 'کیان']);

        return Customer::create(['wp_user_id' => $wpId, 'name' => 'کیان رضایی', 'phone' => $phone, 'email' => $email]);
    }

    protected function signIn(Customer $customer): Customer
    {
        Sanctum::actingAs($customer, ['*'], 'sanctum');

        return $customer;
    }

    /**
     * A published book.
     *
     * @param  array<string, int|array>  $formats  type => price, or type => [price, old_price?, extra attributes…]
     */
    /** $ready: ebooks get a (placeholder) file and audiobooks a chapter, so they can be bought; false = only what the spec says */
    protected function book(array $formats = ['ebook' => 30000], array $attrs = [], bool $ready = true): Book
    {
        static $n = 0;
        $n++;
        $cat = Category::firstOrCreate(['slug' => 'novel'], ['name' => 'رمان', 'icon_key' => 'novel']);
        $book = Book::create($attrs + [
            'title' => "کتاب آزمایشی {$n}", 'slug' => "test-book-{$n}-".uniqid(), 'author' => 'نویسنده', 'publisher' => 'ناشر',
            'year' => 1402, 'pages' => 200, 'category_id' => $cat->id, 'status' => 'published', 'tags' => ['رمان'],
        ]);
        foreach ($formats as $type => $spec) {
            $spec = is_array($spec) ? $spec : [$spec];
            $format = BookFormat::create(($spec[2] ?? []) + ['book_id' => $book->id, 'type' => $type, 'price' => $spec[0], 'old_price' => $spec[1] ?? null, 'meta' => $type]
                + ($ready && $type === 'ebook' ? ['file_path' => "books/test-{$book->id}.enc.json"] : []));
            if ($ready && $type === 'audio') {
                $format->chapters()->create(['sort' => 1, 'title' => 'فصل یکم', 'duration_sec' => 600, 'file_path' => "audio/test-{$book->id}/1.mp3"]);
            }
        }

        return $book->fresh('formats');
    }

    protected function wallet(): TeraWalletDb
    {
        return app(TeraWalletDb::class);
    }
}
