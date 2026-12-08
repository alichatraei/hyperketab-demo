<?php

namespace Tests\Feature\Host;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\PushFakes;
use Tests\Feature\Api\ApiTestCase;

class DoctorTest extends ApiTestCase
{
    use PushFakes;

    public function test_checks_fcm_with_a_dry_run_and_the_vapid_pair_without_sending_or_leaking_keys(): void
    {
        $this->configurePush();
        config(['hyperketab.campaigns.sms_from' => '30005000']);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'ya29.secret-access', 'expires_in' => 3599]),
            'fcm.googleapis.com/v1/projects/hyperketab-test/messages:send' => Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT',
                'message' => 'The registration token is not a valid FCM registration token']], 400),
            'web.push.apple.com/*' => Http::response('', 404),
            '*' => Http::response([], 200),
        ]);

        $this->artisan('hk:doctor', ['--no-zibal' => true])
            ->expectsOutputToContain('✓ FCM service account push@hyperketab-test.iam.gserviceaccount.com · project hyperketab-test')
            ->expectsOutputToContain('✓ Google accepted the service account (OAuth token)')
            ->expectsOutputToContain('✓ FCM reachable from this server (dry run, nothing sent)')
            ->expectsOutputToContain('✓ VAPID key pair is valid')
            ->expectsOutputToContain('✓ Apple Web Push service reachable')
            ->expectsOutputToContain('✓ campaign SMS line 30005000')
            ->doesntExpectOutputToContain('ya29.secret-access')
            ->doesntExpectOutputToContain((string) config('hyperketab.push.vapid_private'))
            ->assertSuccessful();

        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'messages:send') && $r['validate_only'] === true);
    }

    public function test_reports_google_refusing_the_server(): void
    {
        $this->configurePush(web: false);
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['error' => 'access_denied', 'error_description' => 'Forbidden for this region'], 403),
            '*' => Http::response([], 200),
        ]);

        $this->artisan('hk:doctor', ['--no-zibal' => true])
            ->expectsOutputToContain('✗ FCM: Google refused the FCM service account: HTTP 403 Forbidden for this region')
            ->expectsOutputToContain('! VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY not set')
            ->expectsOutputToContain('! SAFIRAK_BULK_FROM not set — campaigns can send push only')
            ->assertSuccessful();
    }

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

    public function test_checks_the_safirak_token_with_the_credit_call_without_sending_sms(): void
    {
        config(['hyperketab.sms' => ['driver' => 'safirak', 'safirak_token' => 'tok_secret_value', 'safirak_pattern' => '1200',
            'safirak_from' => '21000051112', 'safirak_variable' => 'code', 'safirak_base' => 'https://api-payamak.com/api/v3/rest']]);
        Http::fake([
            'api-payamak.com/api/v3/rest/my/credit' => Http::response(['return' => ['status' => 200, 'message' => 'اعتبار کاربر'], 'data' => ['credit' => 23921554]]),
            '*' => Http::response([], 200),
        ]);

        $this->artisan('hk:doctor')
            ->expectsOutputToContain('✓ pattern 1200 from line 21000051112')
            ->expectsOutputToContain('✓ token accepted — credit 23,921,554 rial')
            ->doesntExpectOutputToContain('tok_secret_value')
            ->assertSuccessful();

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'pattern-send'));
    }
}
