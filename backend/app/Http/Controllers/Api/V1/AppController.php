<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Settings;
use Illuminate\Http\JsonResponse;

class AppController extends Controller
{
    /**
     * GET /app/config — public, cacheable for 5 minutes. Support contacts, FAQ and feature switches from «تنظیمات اپ».
     * Unset values are null / [] / false (the app then uses its own built-in texts).
     */
    public function config(): JsonResponse
    {
        $text = function (string $key): ?string {
            $value = Settings::get($key);

            return is_scalar($value) && trim((string) $value) !== '' ? trim((string) $value) : null;
        };
        $faq = collect(Settings::get('faq', []))
            ->filter(fn ($item) => is_array($item) && filled($item['q'] ?? null) && filled($item['a'] ?? null))
            ->map(fn (array $item): array => ['q' => trim((string) $item['q']), 'a' => trim((string) $item['a'])])
            ->values()->all();

        return response()->json([
            'support' => [
                'phone' => $text('support.phone'),
                'email' => $text('support.email'),
                'hours' => $text('support.hours'),
                'telegram' => $text('support.telegram'),
                'whatsapp' => $text('support.whatsapp'),
            ],
            'faq' => $faq,
            'invite' => ['enabled' => (bool) Settings::get('invite.enabled', false)],
            // the web app subscribes to Web Push with this VAPID public key (null = push off on the web)
            'push' => ['webKey' => ((string) config('hyperketab.push.vapid_public')) ?: null],
        ])->header('Cache-Control', 'public, max-age=300');
    }
}
