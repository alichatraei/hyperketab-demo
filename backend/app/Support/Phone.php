<?php

namespace App\Support;

/** Iranian mobile numbers: everything is stored and compared as 09xxxxxxxxx. */
final class Phone
{
    /**
     * «۰۹۱۲ ۱۲۳ ۴۵۶۷», +989121234567, 00989121234567, 989121234567, 9121234567 → 09121234567.
     * Returns null when it is not an Iranian mobile number.
     */
    public static function normalize(?string $phone): ?string
    {
        $d = preg_replace('/\D+/', '', Digits::latin($phone)) ?? '';
        if (str_starts_with($d, '0098')) {
            $d = substr($d, 4);
        } elseif (str_starts_with($d, '98') && strlen($d) === 12) {
            $d = substr($d, 2);
        }
        if (strlen($d) === 10 && $d[0] === '9') {
            $d = '0'.$d;
        }

        return preg_match('/^09\d{9}$/', $d) ? $d : null;
    }

    /** Spellings of the same number that may be stored in WordPress usermeta. */
    public static function variants(string $normalized): array
    {
        $n = substr($normalized, 1); // 9121234567
        $latin = [$normalized, $n, '98'.$n, '+98'.$n, '0098'.$n, '+98 '.$n, '+980'.$n];

        return array_values(array_unique(array_merge($latin, array_map([Digits::class, 'persian'], [$normalized, $n]))));
    }

    /** 09121234567 → ۰۹۱۲•••۴۵۶۷ (licence watermark). */
    public static function mask(?string $phone): ?string
    {
        $p = self::normalize($phone);
        if (! $p) {
            return null;
        }

        return Digits::persian(substr($p, 0, 4)).'•••'.Digits::persian(substr($p, -4));
    }
}
