<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Admin-editable app settings (table `settings`: key → JSON value), edited on «تنظیمات اپ» in the admin panel and
 * served to the app by GET /api/v1/app/config. All values are cached together for 5 minutes; set() clears the cache.
 *
 * Keys: support.phone, support.email, support.hours, support.telegram, support.whatsapp (full https links),
 * faq ([{q, a}, …]), invite.enabled (bool — stored only, there is no referral logic yet).
 */
final class Settings
{
    public const CACHE_KEY = 'hk:settings';

    public const CACHE_TTL = 300;

    /** @return array<string, mixed> */
    public static function all(): array
    {
        return Cache::remember(self::CACHE_KEY, self::CACHE_TTL, fn (): array => DB::table('settings')->pluck('value', 'key')
            ->map(fn ($value) => $value === null ? null : json_decode((string) $value, true))
            ->all());
    }

    /** The stored value, or $default when the key is unset (or null). */
    public static function get(string $key, mixed $default = null): mixed
    {
        return self::all()[$key] ?? $default;
    }

    public static function set(string $key, mixed $value): void
    {
        self::setMany([$key => $value]);
    }

    /** @param  array<string, mixed>  $values */
    public static function setMany(array $values): void
    {
        if ($values === []) {
            return;
        }
        $now = now();
        $rows = [];
        foreach ($values as $key => $value) {
            $rows[] = ['key' => (string) $key, 'value' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_at' => $now, 'updated_at' => $now];
        }
        DB::table('settings')->upsert($rows, ['key'], ['value', 'updated_at']);
        self::flush();
    }

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
