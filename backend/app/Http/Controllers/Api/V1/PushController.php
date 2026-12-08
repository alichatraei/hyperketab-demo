<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\V1\Concerns\ReadsDeviceHeaders;
use App\Http\Controllers\Controller;
use App\Models\PushToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Where the app can be reached with a push: one token per device of a signed-in customer. */
class PushController extends Controller
{
    use ReadsDeviceHeaders;

    /** per customer; older ones (phones not opened for long) make room */
    private const MAX_PER_CUSTOMER = 10;

    /**
     * PUT /push/token {provider: fcm, token: "<FCM registration token>"}
     *               | {provider: webpush, token: {endpoint, keys: {p256dh, auth}}}  (PushSubscription.toJSON())
     * Sent on every app start while notifications are on: it also refreshes last_seen_at.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['provider' => ['required', 'in:fcm,webpush'], 'token' => ['required']]);
        $provider = $data['provider'];
        if ($provider === 'fcm') {
            $request->validate(['token' => ['string', 'min:20', 'max:4096', 'regex:/^[\w:\-.]+$/']]);
            $raw = (string) $data['token'];
        } else {
            $request->validate([
                'token' => ['array'],
                'token.endpoint' => ['required', 'string', 'max:1000', 'url', 'starts_with:https://'],
                'token.keys.p256dh' => ['required', 'string', 'max:120', 'regex:/^[\w-]+=*$/'],
                'token.keys.auth' => ['required', 'string', 'max:60', 'regex:/^[\w-]+=*$/'],
            ]);
            $raw = json_encode([
                'endpoint' => $data['token']['endpoint'],
                'keys' => ['p256dh' => $data['token']['keys']['p256dh'], 'auth' => $data['token']['keys']['auth']],
            ], JSON_UNESCAPED_SLASHES);
        }
        $customer = $request->user();
        [$deviceId, , $platform] = $this->deviceHeaders($request);
        $hash = PushToken::hashOf($provider, $raw);

        DB::transaction(function () use ($customer, $deviceId, $platform, $provider, $raw, $hash) {
            // the same phone/browser was signed in to another account before: from now on it belongs to this one
            $token = PushToken::query()->where('token_hash', $hash)->lockForUpdate()->first() ?? new PushToken(['token_hash' => $hash]);
            $token->fill([
                'customer_id' => $customer->id,
                'device_id' => $deviceId,
                'provider' => $provider,
                'token' => $raw,
                'platform' => $platform ?? ($provider === 'webpush' ? 'web' : 'android'),
                'last_seen_at' => now(),
            ])->save();
            // a device that got a new token: the old one is dead
            if ($deviceId) {
                PushToken::query()->where('customer_id', $customer->id)->where('device_id', $deviceId)->whereKeyNot($token->id)->delete();
            }
            $extra = PushToken::query()->where('customer_id', $customer->id)->orderByDesc('last_seen_at')->orderByDesc('id')
                ->skip(self::MAX_PER_CUSTOMER)->take(100)->pluck('id');
            if ($extra->isNotEmpty()) {
                PushToken::query()->whereKey($extra)->delete();
            }
        });

        return response()->json(['ok' => true]);
    }

    /** DELETE /push/token — notifications turned off in the app (or signing out): this device gets no more pushes. */
    public function destroy(Request $request): JsonResponse
    {
        [$deviceId] = $this->deviceHeaders($request);
        if (! $deviceId) {
            throw new ApiException('شناسه دستگاه ارسال نشده است.', 422);
        }
        PushToken::forgetDevice($request->user()->id, $deviceId);

        return response()->json(['ok' => true]);
    }
}
