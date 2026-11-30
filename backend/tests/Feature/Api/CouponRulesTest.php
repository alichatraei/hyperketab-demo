<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Services\CouponService;
use Illuminate\Support\Facades\Http;

/**
 * H3: pending orders hold their coupon use (no limit bypass with several unpaid checkouts);
 * H4: WooCommerce restrictions the app cannot apply are refused, maximum spend / sale items are enforced;
 * M5: a fixed coupon for one format never discounts more than that format.
 */
class CouponRulesTest extends ApiTestCase
{
    /** the WooCommerce REST coupon the fake website returns */
    private array $coupon = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['hyperketab.wordpress.url' => 'https://shop.test', 'hyperketab.woocommerce' => ['key' => 'ck', 'secret' => 'cs', 'fake' => false, 'auth' => 'query', 'timeout' => 5]]);
        Http::fake([
            'shop.test/wp-json/wc/v3/orders*' => Http::response(['id' => 7001], 201),
            'shop.test/wp-json/wc/v3/coupons*' => fn () => Http::response([$this->coupon]),
            'gateway.zibal.ir/v1/request' => Http::sequence()->push(['result' => 100, 'trackId' => 1001])->push(['result' => 100, 'trackId' => 1002])->push(['result' => 100, 'trackId' => 1003]),
            'gateway.zibal.ir/v1/verify' => Http::response(['result' => 100, 'amount' => 400000, 'refNumber' => 'R']),
        ]);
    }

    private function coupon(string $code, array $fields = []): int
    {
        $id = $this->wpCoupon($code, ['discount_type' => $fields['discount_type'] ?? 'percent', 'coupon_amount' => $fields['amount'] ?? '50']);
        $this->coupon = $fields + [
            'id' => $id, 'code' => $code, 'discount_type' => 'percent', 'amount' => '50.00', 'description' => '',
            'minimum_amount' => '0.00', 'maximum_amount' => '0.00', 'date_expires_gmt' => null, 'usage_limit' => null,
            'usage_limit_per_user' => null, 'usage_count' => 0, 'status' => 'publish', 'email_restrictions' => [], 'meta_data' => [],
            'product_ids' => [], 'excluded_product_ids' => [], 'product_categories' => [], 'excluded_product_categories' => [],
            'exclude_sale_items' => false,
        ];

        return $id;
    }

    private function order(int $bookId, string $coupon, string $format = 'ebook', array $extra = [])
    {
        return $this->postJson('/api/v1/orders', ['items' => [['book_id' => $bookId, 'format' => $format]], 'coupon' => $coupon, 'pay' => 'gateway'] + $extra);
    }

    public function test_a_per_user_limit_cannot_be_bypassed_with_several_pending_orders(): void
    {
        $couponId = $this->coupon('once', ['usage_limit_per_user' => 1]);
        $this->signIn($this->customer('09124444444'));
        $b1 = $this->book(['ebook' => 80000]);
        $b2 = $this->book(['ebook' => 80000]);

        $this->order($b1->id, 'once')->assertCreated()->assertJsonPath('order.couponOff', 40000);
        $this->order($b2->id, 'once')->assertStatus(422)->assertJson(['message' => 'شما قبلاً از این کد تخفیف استفاده کرده‌اید.']);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'once', 'lines' => [['format' => 'ebook', 'amount' => 80000]]])->assertStatus(422);

        $this->get('/payments/zibal/callback?trackId=1001&success=1')->assertRedirectContains('ok=1');
        $this->assertSame(1, Order::whereNotNull('paid_at')->where('coupon', 'ONCE')->count());
        $this->assertCount(1, $this->couponMeta($couponId, '_used_by'));
        $this->order($b2->id, 'once')->assertStatus(422);
    }

    public function test_an_abandoned_pending_order_stops_holding_the_coupon_after_30_minutes(): void
    {
        $this->coupon('once', ['usage_limit_per_user' => 1]);
        $this->signIn($this->customer());
        $b1 = $this->book(['ebook' => 80000]);
        $b2 = $this->book(['ebook' => 80000]);

        $this->order($b1->id, 'once')->assertCreated();
        $this->travel(29)->minutes();
        $this->order($b2->id, 'once')->assertStatus(422);
        $this->travel(2)->minutes();
        $this->order($b2->id, 'once')->assertCreated();
    }

    public function test_a_total_usage_limit_counts_other_customers_pending_orders(): void
    {
        $this->coupon('first100', ['usage_limit' => 3, 'usage_count' => 2]);
        $book = $this->book(['ebook' => 80000]);

        $this->signIn($this->customer('09121111111'));
        $this->order($book->id, 'first100')->assertCreated();
        $this->signIn($this->customer('09122222222'));
        $this->order($book->id, 'first100')->assertStatus(422)->assertJson(['message' => 'ظرفیت استفاده از این کد تخفیف تمام شده است.']);

        // a failed (cancelled) payment frees it again
        $this->get('/payments/zibal/callback?trackId=1001&success=0');
        $this->order($book->id, 'first100')->assertCreated();
    }

    public function test_coupons_with_restrictions_the_app_cannot_apply_are_refused(): void
    {
        $this->signIn($this->customer());
        $lines = ['lines' => [['format' => 'ebook', 'amount' => 250000]]];
        $cases = [
            ['product_ids' => [424242]],
            ['excluded_product_ids' => [5]],
            ['product_categories' => [12]],
            ['excluded_product_categories' => [13]],
            ['discount_type' => 'fixed_product', 'amount' => '10000'],
            ['discount_type' => 'percent_product'],
            ['discount_type' => 'percent', 'limit_usage_to_x_items' => 1],
        ];
        foreach ($cases as $i => $fields) {
            $this->coupon("gift{$i}", $fields + ['amount' => '100.00']);
            $this->postJson('/api/v1/cart/coupon', ['code' => "gift{$i}"] + $lines)
                ->assertStatus(422)->assertExactJson(['message' => 'این کد تخفیف فقط در سایت هایپر کتاب قابل استفاده است.']);
        }

        $book = $this->book(['ebook' => 250000]);
        $this->coupon('gift', ['product_ids' => [424242], 'amount' => '100.00']);
        $this->order($book->id, 'gift')->assertStatus(422);
        $this->assertSame(0, Order::count());
    }

    public function test_maximum_spend_is_enforced(): void
    {
        $this->signIn($this->customer());
        $this->coupon('small', ['amount' => '10.00', 'maximum_amount' => '100000.00']);

        $this->postJson('/api/v1/cart/coupon', ['code' => 'small', 'lines' => [['format' => 'ebook', 'amount' => 100000]]])
            ->assertOk()->assertJsonPath('off', 10000)->assertJsonPath('coupon.maxSpend', 100000);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'small', 'lines' => [['format' => 'ebook', 'amount' => 100001]]])
            ->assertStatus(422)->assertJson(['message' => 'این کد برای خرید تا سقف ۱۰۰٬۰۰۰ تومان است.']);
    }

    public function test_sale_items_do_not_count_when_the_coupon_excludes_them(): void
    {
        $this->signIn($this->customer());
        $this->coupon('nosale', ['amount' => '50.00', 'exclude_sale_items' => true]);
        $onSale = $this->book(['ebook' => [60000, 80000]]); // old/strike price → on sale
        $full = $this->book(['audio' => 40000]);

        $this->postJson('/api/v1/cart/coupon', ['code' => 'nosale', 'lines' => [['format' => 'ebook', 'amount' => 60000, 'sale' => true], ['format' => 'audio', 'amount' => 40000]]])
            ->assertOk()->assertJsonPath('off', 20000)->assertJsonPath('coupon.excludeSale', true);
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $onSale->id, 'format' => 'ebook'], ['book_id' => $full->id, 'format' => 'audio']], 'coupon' => 'nosale', 'pay' => 'gateway'])
            ->assertCreated()->assertJsonPath('order.couponOff', 20000)->assertJsonPath('order.total', 80000);

        // only sale items → the coupon does not apply (the client's sale flag is not trusted for orders)
        $this->order($onSale->id, 'nosale')->assertStatus(422)->assertJson(['message' => 'این کد تخفیف برای کتاب‌های تخفیف‌دار قابل استفاده نیست.']);
    }

    public function test_a_fixed_coupon_for_one_format_is_capped_at_that_formats_amount(): void
    {
        $service = app(CouponService::class);
        $coupon = ['code' => 'X', 'amount' => 50000, 'format' => 'ebook', 'expires' => now()->addDay()->getTimestampMs()];
        $this->assertSame(10000, $service->discount($coupon, [['format' => 'ebook', 'amount' => 10000], ['format' => 'print', 'amount' => 100000]]));
        $this->assertSame(50000, $service->discount($coupon, [['format' => 'ebook', 'amount' => 70000], ['format' => 'print', 'amount' => 100000]]));
        // without a format the whole cart is the base, as before
        $this->assertSame(50000, $service->discount(['format' => null] + $coupon, [['format' => 'ebook', 'amount' => 10000], ['format' => 'print', 'amount' => 100000]]));

        $this->signIn($this->customer());
        $this->coupon('ebook50', ['discount_type' => 'fixed_cart', 'amount' => '50000', 'meta_data' => [['key' => 'hk_format', 'value' => 'ebook']]]);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'ebook50', 'lines' => [['format' => 'ebook', 'amount' => 10000], ['format' => 'print', 'amount' => 100000]]])
            ->assertOk()->assertJsonPath('off', 10000);
    }
}
