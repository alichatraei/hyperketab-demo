<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where to push the app's notifications for one customer on one device: an FCM registration token (Android app) or a
 * Web Push subscription (the PWA; `token` holds its JSON {endpoint, keys: {p256dh, auth}}).
 */
class PushToken extends Model
{
    public const PROVIDERS = ['fcm' => 'اپ اندروید', 'webpush' => 'وب‌اپ'];

    protected $fillable = ['customer_id', 'device_id', 'provider', 'token', 'token_hash', 'platform', 'last_seen_at'];

    protected $casts = ['last_seen_at' => 'datetime'];

    protected $hidden = ['token'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** One hash per physical destination: the FCM token, or the Web Push endpoint (its keys can be re-issued). */
    public static function hashOf(string $provider, string $token): string
    {
        if ($provider === 'webpush') {
            $token = (string) (json_decode($token, true)['endpoint'] ?? $token);
        }

        return hash('sha256', $provider.'|'.$token);
    }

    /** @return array{endpoint: string, keys: array{p256dh: string, auth: string}}|null */
    public function subscription(): ?array
    {
        $sub = json_decode($this->token, true);

        return is_array($sub) && isset($sub['endpoint'], $sub['keys']['p256dh'], $sub['keys']['auth']) ? $sub : null;
    }

    /** A device was signed out (logout, «دستگاه‌های فعال», the admin): it gets no more pushes for this customer. */
    public static function forgetDevice(int $customerId, ?string $deviceId): void
    {
        if ($deviceId) {
            self::query()->where('customer_id', $customerId)->where('device_id', $deviceId)->delete();
        }
    }
}
