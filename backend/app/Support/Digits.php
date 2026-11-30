<?php

namespace App\Support;

final class Digits
{
    private const PERSIAN = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    private const ARABIC = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    /** Persian/Arabic-Indic digits → ASCII. */
    public static function latin(?string $s): string
    {
        $s = (string) $s;

        return str_replace(self::ARABIC, range(0, 9), str_replace(self::PERSIAN, range(0, 9), $s));
    }

    /** ASCII digits → Persian. */
    public static function persian(string|int|null $s): string
    {
        return str_replace(range(0, 9), self::PERSIAN, (string) $s);
    }
}
