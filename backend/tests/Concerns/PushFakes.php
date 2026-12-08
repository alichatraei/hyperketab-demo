<?php

namespace Tests\Concerns;

use App\Models\Customer;
use App\Models\PushToken;
use App\Services\Push\WebPushCrypto;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Throw-away push credentials for tests: a generated Firebase service account, VAPID pair and browser subscriptions. */
trait PushFakes
{
    protected function configurePush(bool $fcm = true, bool $web = true): void
    {
        if ($fcm) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            openssl_pkey_export($key, $pem);
            $path = tempnam(sys_get_temp_dir(), 'fcm');
            file_put_contents($path, json_encode([
                'type' => 'service_account', 'project_id' => 'hyperketab-test', 'private_key' => $pem,
                'client_email' => 'push@hyperketab-test.iam.gserviceaccount.com', 'token_uri' => 'https://oauth2.googleapis.com/token',
            ]));
            config(['hyperketab.push.fcm_credentials' => $path]);
        }
        if ($web) {
            $keys = WebPushCrypto::generateVapidKeys();
            config(['hyperketab.push.vapid_public' => $keys['public'], 'hyperketab.push.vapid_private' => $keys['private']]);
        }
    }

    /** OAuth + FCM + push-service fakes; $dead = FCM tokens / web endpoints the services report as gone. */
    protected function fakePushServices(array $dead = []): void
    {
        Http::fake(function (Request $r) use ($dead) {
            if (str_contains($r->url(), 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'ya29.test-token', 'expires_in' => 3599]);
            }
            if (str_contains($r->url(), 'fcm.googleapis.com/v1/projects/hyperketab-test/messages:send')) {
                if (in_array($r['message']['token'] ?? null, $dead, true)) {
                    return Http::response(['error' => ['code' => 404, 'message' => 'Requested entity was not found.', 'status' => 'NOT_FOUND',
                        'details' => [['@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED']]]], 404);
                }

                return Http::response(['name' => 'projects/hyperketab-test/messages/0:1']);
            }
            if (str_starts_with($r->url(), 'https://web.push.apple.com/') || str_starts_with($r->url(), 'https://fcm.googleapis.com/fcm/send/')) {
                return in_array($r->url(), $dead, true) ? Http::response('', 410) : Http::response('', 201);
            }
            if (str_contains($r->url(), 'api-payamak.com')) {
                return Http::response(['return' => ['status' => 200, 'message' => 'ok'], 'data' => ['messageid' => 8792343, 'credit' => 5000000]]);
            }

            return Http::response('unexpected '.$r->url(), 500);
        });
    }

    protected function fcmToken(Customer $customer, string $token, string $device = 'dev-a'): PushToken
    {
        return PushToken::create(['customer_id' => $customer->id, 'device_id' => $device, 'provider' => 'fcm', 'token' => $token,
            'token_hash' => PushToken::hashOf('fcm', $token), 'platform' => 'android', 'last_seen_at' => now()]);
    }

    protected function webToken(Customer $customer, string $endpoint, string $device = 'web-a'): PushToken
    {
        $json = json_encode($this->subscription($endpoint), JSON_UNESCAPED_SLASHES);

        return PushToken::create(['customer_id' => $customer->id, 'device_id' => $device, 'provider' => 'webpush', 'token' => $json,
            'token_hash' => PushToken::hashOf('webpush', $json), 'platform' => 'web', 'last_seen_at' => now()]);
    }

    /** a PushSubscription.toJSON() of a browser (fresh P-256 key) */
    protected function subscription(string $endpoint): array
    {
        [, $public] = WebPushCrypto::newKeyPair();

        return ['endpoint' => $endpoint, 'keys' => ['p256dh' => WebPushCrypto::b64e($public), 'auth' => WebPushCrypto::b64e(random_bytes(16))]];
    }
}
