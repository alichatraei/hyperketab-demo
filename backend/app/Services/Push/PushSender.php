<?php

namespace App\Services\Push;

use App\Models\PushToken;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends one notification to many push tokens at once (FCM for the Android app, Web Push for the PWA), a few dozen
 * requests in parallel (Http::pool = curl_multi, no proc_open needed). Tokens the push service reports as gone are
 * deleted. Never throws: every token gets a result.
 */
class PushSender
{
    private const PARALLEL = 25;

    public function __construct(private readonly Fcm $fcm) {}

    /**
     * @param  Collection<int, PushToken>  $tokens
     * @param  array<string, string>  $data  what a tap opens: {cid, link?, id?, cat?}
     * @return array<int, array{status: 'sent'|'dead'|'failed', error: ?string}> by token id
     */
    public function send(Collection $tokens, string $title, string $body, array $data): array
    {
        $results = [];
        $fcmAuth = null;
        $fcmError = null;
        if ($tokens->contains('provider', 'fcm')) {
            try {
                $fcmAuth = $this->fcm->accessToken();
            } catch (Throwable $e) {
                $fcmError = mb_substr($e->getMessage(), 0, 250);
            }
        }
        $vapid = [(string) config('hyperketab.push.vapid_public'), (string) config('hyperketab.push.vapid_private'), (string) config('hyperketab.push.vapid_subject')];
        $webPayload = json_encode(['title' => $title, 'body' => $body, 'data' => (object) $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ready = [];
        foreach ($tokens as $t) {
            if ($t->provider === 'fcm') {
                if ($fcmAuth === null) {
                    $results[$t->id] = ['status' => 'failed', 'error' => $fcmError ?? 'FCM is not configured'];

                    continue;
                }
                $ready[] = [$t, fn (Pool $pool) => $this->fcm->send($pool, (string) $t->id, $fcmAuth, Fcm::message($t->token, $title, $body, $data))];
            } elseif ($t->provider === 'webpush') {
                $sub = $t->subscription();
                if (! $sub) {
                    $results[$t->id] = ['status' => 'dead', 'error' => 'invalid subscription'];

                    continue;
                }
                try {
                    $auth = WebPushCrypto::vapidHeader($sub['endpoint'], ...$vapid);
                    $encrypted = WebPushCrypto::encrypt($webPayload, $sub['keys']['p256dh'], $sub['keys']['auth']);
                } catch (Throwable $e) {
                    $results[$t->id] = ['status' => 'failed', 'error' => 'Web Push: '.mb_substr($e->getMessage(), 0, 200)];

                    continue;
                }
                $ready[] = [$t, fn (Pool $pool) => $pool->as((string) $t->id)
                    ->withHeaders(['Authorization' => $auth, 'TTL' => (string) config('hyperketab.push.ttl', 259200), 'Urgency' => 'normal', 'Content-Encoding' => 'aes128gcm'])
                    ->withBody($encrypted, 'application/octet-stream')
                    ->timeout((int) config('hyperketab.push.timeout', 15))
                    ->post($sub['endpoint'])];
            } else {
                $results[$t->id] = ['status' => 'dead', 'error' => 'unknown provider'];
            }
        }

        foreach (array_chunk($ready, self::PARALLEL) as $chunk) {
            $responses = Http::pool(fn (Pool $pool) => array_map(fn (array $r) => $r[1]($pool), $chunk));
            foreach ($chunk as [$t]) {
                $res = $responses[(string) $t->id] ?? null;
                $results[$t->id] = $res instanceof Response
                    ? $this->result($t->provider, $res)
                    : ['status' => 'failed', 'error' => mb_substr($res instanceof Throwable ? $res->getMessage() : 'no response', 0, 250)];
            }
        }

        $dead = array_keys(array_filter($results, fn (array $r) => $r['status'] === 'dead'));
        if ($dead) {
            PushToken::query()->whereKey($dead)->delete();
        }

        return $results;
    }

    /** @return array{status: 'sent'|'dead'|'failed', error: ?string} */
    private function result(string $provider, Response $res): array
    {
        if ($provider === 'fcm') {
            [$status, $error] = Fcm::classify($res);

            return ['status' => $status, 'error' => $error];
        }
        if ($res->successful()) {
            return ['status' => 'sent', 'error' => null];
        }
        $error = 'Web Push '.$res->status().': '.mb_substr(trim($res->body()), 0, 150);

        // 404/410: the browser dropped the subscription (app removed, permission revoked)
        return ['status' => in_array($res->status(), [404, 410], true) ? 'dead' : 'failed', 'error' => $error];
    }
}
