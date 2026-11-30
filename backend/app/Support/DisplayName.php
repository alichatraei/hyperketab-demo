<?php

namespace App\Support;

/**
 * Public names of reviewers: first name + the first letter of the last name («سارا محمدی» → «سارا م.»).
 * Never a full surname, an e-mail address or a phone number — those become «کاربر هایپر کتاب».
 */
final class DisplayName
{
    public const FALLBACK = 'کاربر هایپر کتاب';

    public static function short(?string $name): string
    {
        $name = html_entity_decode(strip_tags((string) $name), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = trim((string) preg_replace('/[\s\x{00A0}\x{200F}\x{200E}]+/u', ' ', $name));
        if ($name === '' || str_contains($name, '@') || preg_match('/\d{4,}/', Digits::latin(str_replace([' ', '-'], '', $name)))) {
            return self::FALLBACK;
        }
        $parts = explode(' ', $name);
        $first = mb_substr($parts[0], 0, 30);
        if (count($parts) === 1) {
            return $first;
        }
        $initial = mb_substr(trim(end($parts), '.'), 0, 1);

        return $initial === '' ? $first : $first.' '.$initial.'.';
    }
}
