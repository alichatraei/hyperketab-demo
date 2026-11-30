<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Support\Facades\Http;

/**
 * App orders reach WooCommerce with the coupon as a fee line, so the backend counts the coupon on the website
 * itself (usage_count + `_used_by`, like WooCommerce) and enforces WooCommerce's per-user limit.
 */
class CouponUsageTest extends ApiTestCase
{
    private function buyWithCoupon(Customer $customer, string $coupon = 'HYPER10'): Order
    {
        $this->walletRow($customer->wp_user_id, 'credit', 500000);
        $book = $this->book(['ebook' => 80000]);
        $res = $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'coupon' => $coupon, 'pay' => 'wallet'])
            ->assertCreated()
            ->assertJsonPath('order.status', 'delivered')
            ->assertJsonPath('order.couponOff', 8000);

        return Order::where('number', $res->json('orderId'))->firstOrFail();
    }

    public function test_a_paid_order_counts_its_coupon_on_the_website_exactly_once(): void
    {
        $customer = $this->signIn($this->customer());
        $coupon = $this->wpCoupon('Hyper10', ['usage_count' => '4']); // codes match case-insensitively

        $order = $this->buyWithCoupon($customer);

        $this->assertNotNull($order->coupon_recorded_at);
        $this->assertSame(['5'], $this->couponMeta($coupon, 'usage_count'));
        $this->assertSame([(string) $customer->wp_user_id], $this->couponMeta($coupon, '_used_by'));

        // the gateway callback and the reconcile job may both fulfil the same order
        app(OrderService::class)->markPaid($order);
        app(OrderService::class)->markPaid($order->fresh());
        $this->assertTrue(app(OrderService::class)->recordCouponUsage($order->fresh()));
        $this->travel(3)->minutes();
        $this->artisan('hk:push-woo-orders')->expectsOutputToContain('0/0 coupon uses counted')->assertSuccessful();

        $this->assertSame(['5'], $this->couponMeta($coupon, 'usage_count'));
        $this->assertCount(1, $this->couponMeta($coupon, '_used_by'));
    }

    public function test_a_missing_usage_count_row_is_created(): void
    {
        $customer = $this->signIn($this->customer());
        $coupon = $this->wpCoupon('hyper10');
        $this->wp()->table('wp_postmeta')->where('post_id', $coupon)->where('meta_key', 'usage_count')->delete();

        $this->buyWithCoupon($customer);

        $this->assertSame(['1'], $this->couponMeta($coupon, 'usage_count'));
    }

    public function test_the_per_user_limit_is_enforced(): void
    {
        config(['hyperketab.wordpress.url' => 'https://shop.test', 'hyperketab.woocommerce' => ['key' => 'ck', 'secret' => 'cs', 'fake' => false, 'auth' => 'query', 'timeout' => 5]]);
        $couponId = $this->wpCoupon('once', ['discount_type' => 'percent', 'coupon_amount' => '10', 'usage_limit_per_user' => '1']);
        Http::preventStrayRequests();
        Http::fake(['shop.test/wp-json/wc/v3/orders*' => Http::response(['id' => 7001], 201), 'shop.test/wp-json/wc/v3/coupons*' => Http::response([[
            'id' => $couponId, 'code' => 'once', 'discount_type' => 'percent', 'amount' => '10.00', 'description' => '',
            'minimum_amount' => '0.00', 'date_expires_gmt' => null, 'usage_limit' => null, 'usage_limit_per_user' => 1, 'usage_count' => 2,
            'status' => 'publish', 'email_restrictions' => [], 'meta_data' => [],
        ]])]);
        $lines = ['lines' => [['format' => 'ebook', 'amount' => 80000]]];

        $byId = $this->customer('09121111111');
        $byEmail = $this->customer('09122222222', 'Guest@Example.com');
        $pending = $this->customer('09123333333');
        $fresh = $this->customer('09124444444');
        $this->wp()->table('wp_postmeta')->insert([
            ['post_id' => $couponId, 'meta_key' => '_used_by', 'meta_value' => (string) $byId->wp_user_id],
            ['post_id' => $couponId, 'meta_key' => '_used_by', 'meta_value' => 'guest@example.com'], // a guest order on the site
        ]);
        // paid in the app, not counted on the website yet (the write failed) — still a use
        Order::create(['number' => 'HK-555001', 'customer_id' => $pending->id, 'status' => 'delivered', 'items' => [], 'subtotal' => 0, 'total' => 0,
            'pay_method' => 'wallet', 'coupon' => 'ONCE', 'coupon_off' => 1000, 'paid_at' => now()]);

        foreach ([$byId, $byEmail, $pending] as $customer) {
            $this->signIn($customer);
            $this->postJson('/api/v1/cart/coupon', ['code' => 'once'] + $lines)->assertStatus(422)
                ->assertExactJson(['message' => 'شما قبلاً از این کد تخفیف استفاده کرده‌اید.']);
        }

        $this->signIn($fresh);
        $this->postJson('/api/v1/cart/coupon', ['code' => 'once'] + $lines)->assertOk()->assertJsonPath('off', 8000);
        $this->walletRow($fresh->wp_user_id, 'credit', 500000);
        $book = $this->book(['ebook' => 80000]);
        $this->postJson('/api/v1/orders', ['items' => [['book_id' => $book->id, 'format' => 'ebook']], 'coupon' => 'once', 'pay' => 'wallet'])->assertCreated();
        $this->assertContains((string) $fresh->wp_user_id, $this->couponMeta($couponId, '_used_by'));

        // …and now it is used up for them too
        $this->postJson('/api/v1/cart/coupon', ['code' => 'once'] + $lines)->assertStatus(422);
    }

    public function test_a_read_only_website_database_never_breaks_the_payment_and_is_retried(): void
    {
        $customer = $this->signIn($this->customer());
        $coupon = $this->wpCoupon('hyper10');
        // the website DB user may write the wallet tables but not wp_postmeta
        $this->wp()->unprepared("CREATE TRIGGER ro_insert BEFORE INSERT ON wp_postmeta BEGIN SELECT RAISE(ABORT, 'INSERT command denied'); END;");
        $this->wp()->unprepared("CREATE TRIGGER ro_update BEFORE UPDATE ON wp_postmeta BEGIN SELECT RAISE(ABORT, 'UPDATE command denied'); END;");

        $order = $this->buyWithCoupon($customer);

        $this->assertNotNull($order->paid_at);
        $this->assertTrue($customer->owns(collect($order->items)->first()['book_id'], 'ebook'));
        $this->assertNull($order->coupon_recorded_at);
        $this->assertSame(['0'], $this->couponMeta($coupon, 'usage_count'));
        $this->assertSame([], $this->couponMeta($coupon, '_used_by'));

        // still failing → the scheduled retry reports it and changes nothing
        $this->travel(3)->minutes();
        $this->artisan('hk:push-woo-orders')->expectsOutputToContain('0/1 coupon uses counted')->assertFailed();

        $this->wp()->unprepared('DROP TRIGGER ro_insert');
        $this->wp()->unprepared('DROP TRIGGER ro_update');
        $this->artisan('hk:push-woo-orders')->expectsOutputToContain('1/1 coupon uses counted')->assertSuccessful();
        $this->artisan('hk:push-woo-orders')->expectsOutputToContain('0/0 coupon uses counted')->assertSuccessful();

        $this->assertNotNull($order->fresh()->coupon_recorded_at);
        $this->assertSame(['1'], $this->couponMeta($coupon, 'usage_count'));
        $this->assertSame([(string) $customer->wp_user_id], $this->couponMeta($coupon, '_used_by'));
    }
}
