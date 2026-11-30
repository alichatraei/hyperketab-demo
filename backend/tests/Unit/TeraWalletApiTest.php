<?php

namespace Tests\Unit;

use App\Exceptions\InsufficientBalance;
use App\Models\Customer;
use App\Services\Wallet\TeraWalletApi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\WordPressDatabase;
use Tests\TestCase;

class TeraWalletApiTest extends TestCase
{
    use RefreshDatabase, WordPressDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpWordPress();
        config(['hyperketab.wordpress.url' => 'https://shop.test', 'hyperketab.woocommerce.key' => 'ck_test', 'hyperketab.woocommerce.secret' => 'cs_test', 'hyperketab.woocommerce.auth' => 'basic']);
        $this->wpUser(['ID' => 42, 'user_email' => 'reader@example.com']);
        Customer::create(['wp_user_id' => 42, 'email' => 'reader@example.com']);
    }

    public function test_the_wallet_is_addressed_by_the_current_website_email_not_the_apps_copy(): void
    {
        Http::fake(['shop.test/wp-json/wc/v3/wallet/balance*' => Http::response(['balance' => 500]), 'shop.test/wp-json/wc/v3/wallet' => Http::response(['response' => 'success', 'id' => 5])]);
        // changed on the website after the app cached it; the old address now belongs to someone else
        $this->wp()->table('wp_users')->where('ID', 42)->update(['user_email' => 'reader.new@example.com']);
        $this->wpUser(['user_email' => 'reader@example.com']);
        $w = app(TeraWalletApi::class);

        $this->assertSame(500, $w->balance(42));
        $w->credit(42, 1000, 'x');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'email=reader.new%40example.com'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['email'] === 'reader.new@example.com');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'email=reader%40example.com') || ($r->method() === 'POST' && $r['email'] === 'reader@example.com'));

        // gone from the website → no wallet call at all
        $this->expectException(RuntimeException::class);
        $w->balance(4242);
    }

    public function test_find_by_marker_searches_the_last_100_transactions(): void
    {
        Http::fake(['shop.test/wp-json/wc/v3/wallet*' => Http::response([
            ['transaction_id' => '70', 'type' => 'credit', 'amount' => '1000', 'details' => 'افزایش موجودی [HK-PAY-12]', 'date' => '2026-11-29 10:00:00'],
            ['transaction_id' => '71', 'type' => 'debit', 'amount' => '500', 'details' => 'پرداخت سفارش [HK-ORD-HK-100200]', 'date' => '2026-11-29 11:00:00'],
        ])]);
        $w = app(TeraWalletApi::class);

        $this->assertSame('70', $w->findByMarker(42, '[HK-PAY-12]'));
        $this->assertSame('71', $w->findByMarker(42, '[HK-ORD-HK-100200]'));
        $this->assertNull($w->findByMarker(42, '[HK-PAY-1]'));
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'per_page=100'));
    }

    public function test_balance_accepts_an_object_or_a_bare_number(): void
    {
        Http::fakeSequence('shop.test/*')
            ->push(['balance' => '12500.00', 'currency' => 'IRT'])
            ->push('7300')
            ->push(['data' => ['balance' => 100]]);
        $w = app(TeraWalletApi::class);

        $this->assertSame(12500, $w->balance(42));
        $this->assertSame(7300, $w->balance(42));
        $this->assertSame(100, $w->balance(42));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://shop.test/wp-json/wc/v3/wallet/balance?email=reader%40example.com'
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('ck_test:cs_test')));
    }

    public function test_transactions_are_mapped(): void
    {
        Http::fake(['shop.test/wp-json/wc/v3/wallet*' => Http::response([
            ['transaction_id' => '7', 'type' => 'credit', 'amount' => '50000.00000000', 'details' => 'شارژ', 'date' => '2026-11-29 10:00:00'],
            ['transaction_id' => '9', 'type' => 'debit', 'amount' => '20000', 'details' => '<a>خرید</a>', 'date' => '2026-11-30 10:00:00'],
        ])]);

        $t = app(TeraWalletApi::class)->transactions(42, 20);
        $this->assertSame(['9', '7'], array_column($t, 'id'));
        $this->assertSame(['debit', 20000, 'خرید'], [$t[0]['type'], $t[0]['amount'], $t[0]['note']]);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'per_page=20'));
    }

    public function test_credit_and_debit_post_to_the_wallet_endpoint(): void
    {
        Http::fake([
            'shop.test/wp-json/wc/v3/wallet/balance*' => Http::response(['balance' => 30000]),
            'shop.test/wp-json/wc/v3/wallet' => Http::response(['response' => 'success', 'id' => 991]),
        ]);
        $w = app(TeraWalletApi::class);

        $this->assertSame('991', $w->credit(42, 15000, 'افزایش موجودی'));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->data() === ['email' => 'reader@example.com', 'type' => 'credit', 'amount' => 15000, 'note' => 'افزایش موجودی']);

        $this->assertSame('991', $w->debit(42, 30000, 'خرید'));
        $this->expectException(InsufficientBalance::class);
        $w->debit(42, 30001, 'خرید');
    }
}
