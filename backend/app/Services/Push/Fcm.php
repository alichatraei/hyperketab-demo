<?php

namespace App\Services\Push;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Firebase Cloud Messaging HTTP v1 for the Android app, without google/apiclient: the service account signs a JWT
 * (RS256, openssl) that is exchanged for an OAuth access token (cached 50 minutes).
 *
 * Messages are data-only, in the shape expo-notifications presents itself (title / message / body = JSON of the
 * data the app reads from notification.request.content.data, channelId): a tap then reaches the app's response
 * listener also when the app was closed.
 */
class Fcm
{
    private ?array $credentials = null;

    public function configured(): bool
    {
        try {
            $this->credentials();

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }

    /** @return array{client_email: string, private_key: string, project_id: string, token_uri: string} */
    public function credentials(): array
    {
        if ($this->credentials) {
            return $this->credentials;
        }
        $path = (string) config('hyperketab.push.fcm_credentials');
        if ($path === '' || ! is_readable($path)) {
            throw new RuntimeException('FCM_CREDENTIALS is not set or the file is not readable');
        }
        $json = json_decode((string) file_get_contents($path), true);
        if (! is_array($json) || empty($json['client_email']) || empty($json['private_key']) || empty($json['project_id'])) {
            throw new RuntimeException('FCM_CREDENTIALS is not a Firebase service-account JSON file');
        }

        return $this->credentials = [
            'client_email' => $json['client_email'],
            'private_key' => $json['private_key'],
            'project_id' => $json['project_id'],
            'token_uri' => $json['token_uri'] ?? 'https://oauth2.googleapis.com/token',
        ];
    }

    public function accessToken(): string
    {
        $c = $this->credentials();

        return Cache::remember('hk:fcm-token:'.sha1($c['client_email']), 3000, function () use ($c) {
            $aud = $c['token_uri'];
            $now = time();
            $enc = fn (array $v) => WebPushCrypto::b64e(json_encode($v, JSON_UNESCAPED_SLASHES));
            $unsigned = $enc(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$enc([
                'iss' => $c['client_email'],
                'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
                'aud' => $aud,
                'iat' => $now,
                'exp' => $now + 3600,
            ]);
            $sig = '';
            if (! openssl_sign($unsigned, $sig, $c['private_key'], OPENSSL_ALGO_SHA256)) {
                throw new RuntimeException('cannot sign with the FCM service-account key');
            }
            $res = Http::asForm()->acceptJson()->timeout((int) config('hyperketab.push.timeout', 15))
                ->post((string) (config('hyperketab.push.fcm_oauth_url') ?: $aud), [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $unsigned.'.'.WebPushCrypto::b64e($sig),
                ]);
            if (! $res->successful() || ! $res->json('access_token')) {
                throw new RuntimeException('Google refused the FCM service account: HTTP '.$res->status().' '.mb_substr((string) ($res->json('error_description') ?? $res->json('error') ?? $res->body()), 0, 160));
            }

            return (string) $res->json('access_token');
        });
    }

    public function url(): string
    {
        return rtrim((string) config('hyperketab.push.fcm_endpoint'), '/').'/v1/projects/'.$this->credentials()['project_id'].'/messages:send';
    }

    /** @param array<string, string> $data */
    public static function message(string $token, string $title, string $body, array $data, bool $validateOnly = false): array
    {
        return array_filter([
            'validate_only' => $validateOnly ?: null,
            'message' => [
                'token' => $token,
                'android' => ['priority' => 'HIGH', 'ttl' => (int) config('hyperketab.push.ttl', 259200).'s'],
                'data' => [
                    'channelId' => (string) config('hyperketab.push.android_channel', 'default'),
                    'title' => $title,
                    'message' => $body,
                    'body' => json_encode((object) $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'color' => '#C02E2C',
                ],
            ],
        ], fn ($v) => $v !== null);
    }

    public function send(Pool $pool, string $key, string $accessToken, array $message): void
    {
        $pool->as($key)->withToken($accessToken)->acceptJson()->asJson()
            ->timeout((int) config('hyperketab.push.timeout', 15))
            ->post($this->url(), $message);
    }

    /** @return array{0: 'sent'|'dead'|'failed', 1: ?string} */
    public static function classify(Response $res): array
    {
        if ($res->successful()) {
            return ['sent', null];
        }
        $code = (string) collect((array) $res->json('error.details'))->pluck('errorCode')->filter()->first();
        $status = (string) $res->json('error.status');
        $message = 'FCM '.$res->status().' '.($code ?: $status).': '.mb_substr((string) $res->json('error.message'), 0, 120);
        // the app was uninstalled, or the token is not (any more) a token of this Firebase project
        if (in_array($code, ['UNREGISTERED', 'SENDER_ID_MISMATCH'], true) || $res->status() === 404
            || ($code === 'INVALID_ARGUMENT' && str_contains(strtolower((string) $res->json('error.message')), 'registration token'))) {
            return ['dead', $message];
        }

        return ['failed', $message];
    }
}
