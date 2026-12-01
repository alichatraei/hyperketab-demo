<?php

namespace Tests\Feature\Host;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Api\ApiTestCase;

class DoctorTest extends ApiTestCase
{
    public function test_reports_woocommerce_auth_problems_and_zibal_ip_refusals_without_leaking_secrets(): void
    {
        config([
            'hyperketab.woocommerce.fake' => false,
            'hyperketab.woocommerce.key' => 'ck_secret_key_value',
            'hyperketab.woocommerce.secret' => 'cs_secret_value',
            'hyperketab.zibal.merchant' => 'real-merchant',
        ]);
        Http::fake([
            '*/wp-json/wc/v3/products*' => Http::response([['id' => 1]], 200, ['X-WP-Total' => '299']),
            '*/wp-json/wc/v3/coupons*' => Http::response(['code' => 'woocommerce_rest_cannot_view', 'message' => 'Sorry, you cannot list resources.'], 401),
            '*/wp-json/wc/v3/customers*' => Http::response([], 200, ['X-WP-Total' => '12']),
            'gateway.zibal.ir/v1/request' => Http::response(['result' => 115, 'message' => 'invalid IP 1.2.3.4']),
        ]);

        $this->artisan('hk:doctor')
            ->expectsOutputToContain('✓ read products: HTTP 200 (299)')
            ->expectsOutputToContain('✗ read coupons: HTTP 401 Sorry, you cannot list resources. — keys wrong, or the host strips the Authorization header: try WC_AUTH=query')
            ->expectsOutputToContain('result 115: invalid IP 1.2.3.4')
            ->doesntExpectOutputToContain('ck_secret_key_value')
            ->doesntExpectOutputToContain('cs_secret_value')
            ->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'gateway.zibal.ir') && $r['amount'] === 10000);
    }
}
