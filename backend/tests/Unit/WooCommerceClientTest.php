<?php

namespace Tests\Unit;

use App\Models\Book;
use App\Models\Customer;
use App\Models\Order;
use App\Services\CouponService;
use App\Services\WooCommerce\Client;
use App\Services\WordPress\UserDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\WordPressDatabase;
use Tests\TestCase;

class WooCommerceClientTest extends TestCase
{
    use RefreshDatabase, WordPressDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWordPress();
        config(['hyperketab.wordpress.url' => 'https://shop.test', 'hyperketab.woocommerce' => ['key' => 'ck', 'secret' => 'cs', 'fake' => false, 'auth' => 'query', 'timeout' => 5]]);
    }

    public function test_order_payload_mirrors_the_app_order(): void
    {
        Http::fake(['shop.test/wp-json/wc/v3/orders*' => Http::response(['id' => 5501], 201)]);
        $customer = Customer::create(['wp_user_id' => 77, 'name' => 'کیان', 'phone' => '09121234567', 'email' => 'k@example.com']);
        $book = Book::create(['title' => 'سووشون', 'slug' => 's', 'status' => 'published']);
        $order = Order::create([
            'number' => 'HK-100200', 'customer_id' => $customer->id, 'status' => 'processing', 'pay_method' => 'gateway',
            'items' => [
                ['book_id' => $book->id, 'format' => 'print', 'qty' => 2, 'price' => 90000, 'title' => 'سووشون', 'wc_product_id' => 3301],
                ['book_id' => $book->id, 'format' => 'ebook', 'qty' => 1, 'price' => 40000, 'title' => 'سووشون', 'wc_product_id' => null],
            ],
            'subtotal' => 220000, 'discount' => 0, 'coupon' => 'HYPER10', 'coupon_off' => 22000, 'packaging' => 22000, 'shipping' => 50000,
            'total' => 270000, 'ship_method' => 'post', 'address' => ['receiver' => 'کیان', 'phone' => '09121234567', 'city' => 'شیراز', 'province' => 'فارس', 'line' => 'زند', 'postal' => '7100000000'],
        ]);

        $this->assertSame(5501, app(Client::class)->createOrder($order));

        Http::assertSent(function (Request $r) {
            $d = $r->data();

            return str_starts_with($r->url(), 'https://shop.test/wp-json/wc/v3/orders?consumer_key=ck&consumer_secret=cs')
                && $d['customer_id'] === 77 && $d['set_paid'] === true && $d['payment_method'] === 'zibal'
                && $d['line_items'] === [['product_id' => 3301, 'quantity' => 2, 'subtotal' => '180000', 'total' => '180000']]
                && $d['fee_lines'][0] === ['name' => 'سووشون (کتاب الکترونیک)', 'total' => '40000', 'tax_status' => 'none']
                && $d['fee_lines'][1] === ['name' => 'هزینه چاپ و بسته‌بندی', 'total' => '22000', 'tax_status' => 'none']
                && $d['fee_lines'][2]['total'] === '-22000'
                && $d['shipping_lines'][0]['method_id'] === 'flat_rate' && $d['shipping_lines'][0]['total'] === '50000'
                && $d['billing']['phone'] === '09121234567' && $d['billing']['city'] === 'شیراز'
                && $d['meta_data'][0] === ['key' => '_hk_order_number', 'value' => 'HK-100200'];
        });
    }

    public function test_coupon_lookup_maps_to_the_apps_coupon(): void
    {
        Http::fake(['shop.test/wp-json/wc/v3/coupons*' => Http::response([[
            'id' => 9, 'code' => 'autumn', 'discount_type' => 'percent', 'amount' => '15.00', 'description' => '',
            'minimum_amount' => '50000.00', 'date_expires_gmt' => '2027-01-01T00:00:00', 'usage_limit' => 100, 'usage_count' => 3,
            'status' => 'publish', 'email_restrictions' => [], 'meta_data' => [['key' => '_hk_format', 'value' => 'ebook'], ['key' => 'hk_max', 'value' => '30000']],
        ]])]);

        $c = app(CouponService::class)->find('Autumn');
        $this->assertSame(['code' => 'AUTUMN', 'percent' => 15, 'title' => '۱۵٪ تخفیف', 'max' => 30000, 'min' => 50000, 'format' => 'ebook', 'expires' => 1798761600000], $c);
        $this->assertSame(12000, app(CouponService::class)->discount($c, [['format' => 'ebook', 'amount' => 80000], ['format' => 'print', 'amount' => 100000]]));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'code=autumn'));
    }

    public function test_phone_signup_goes_through_the_customers_endpoint(): void
    {
        Http::fake(['shop.test/wp-json/wc/v3/customers*' => Http::response(['id' => 8123], 201)]);

        $user = app(UserDirectory::class)->create(phone: '۰۹۳۵۱۲۳۴۵۶۷');

        $this->assertSame(['id' => 8123, 'name' => '09351234567', 'email' => '09351234567@app.hyperketab.com', 'phone' => '09351234567'], $user);
        Http::assertSent(fn (Request $r) => $r['email'] === '09351234567@app.hyperketab.com' && $r['username'] === '09351234567'
            && strlen($r['password']) >= 12 && $r['billing']['phone'] === '09351234567'
            && $r['meta_data'] === [['key' => 'dina_user_mobile', 'value' => '09351234567']]);
        $this->assertSame(0, $this->wp()->table('wp_users')->count());
    }

    public function test_find_by_phone_searches_the_verified_keys_in_every_spelling(): void
    {
        $a = $this->wpUser(['user_email' => 'a@example.com'], ['digits_phone_no' => '+98 9121112233']);
        $b = $this->wpUser(['user_email' => 'b@example.com'], ['dina_user_mobile' => '۰۹۱۲۴۴۴۵۵۶۶']);
        // typed by the customer, never verified: shown, but never used to find the account
        $c = $this->wpUser(['user_email' => 'c@example.com'], ['billing_phone' => '09127778899', '_billing_phone' => '09127778899', 'phone_number' => '09127778899']);
        $dir = app(UserDirectory::class);

        $this->assertSame($a, $dir->findByPhone('09121112233')['id']);
        $this->assertSame($b, $dir->findByPhone('+989124445566')['id']);
        $this->assertSame('09124445566', $dir->findByPhone('9124445566')['phone']);
        $this->assertNull($dir->findByPhone('09120000000'));
        $this->assertNull($dir->findByPhone('09127778899'));
        $this->assertSame('09127778899', $dir->find($c)['phone']);
        $this->assertSame($a, $dir->findByEmail('A@Example.com')['id']);
    }
}
