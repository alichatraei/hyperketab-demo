<?php

namespace App\Filament\Support;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use IntlDateFormatter;

/**
 * Persian display helpers for the panels: Persian digits, toman amounts with thousands separators,
 * Jalali dates (via ICU's persian calendar) shown in Tehran time, durations and file sizes.
 */
final class Fa
{
    public const TIMEZONE = 'Asia/Tehran';

    /** summary: BookFix «خلاصه کتاب», priced from the website and listed in the app as «به‌زودی» (not sold yet) */
    public const FORMATS = ['ebook' => 'الکترونیکی', 'audio' => 'صوتی', 'print' => 'چاپی', 'summary' => 'خلاصه کتاب'];

    public const FORMAT_COLORS = ['ebook' => 'info', 'audio' => 'warning', 'print' => 'success', 'summary' => 'gray'];

    public static function digits(string|int|float|null $value): string
    {
        return strtr((string) $value, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    /** 1234567 → «۱٬۲۳۴٬۵۶۷» */
    public static function number(int|float|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return self::digits(number_format((float) $value, 0, '', '٬'));
    }

    /** 1234567 → «۱٬۲۳۴٬۵۶۷ تومان» */
    public static function toman(int|float|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return self::number($value).' تومان';
    }

    /** Jalali date + time in Tehran, e.g. «۹ آذر ۱۴۰۵، ۱۳:۳۰». */
    public static function dateTime(DateTimeInterface|string|null $value): string
    {
        return self::jalali($value, 'd MMMM y، HH:mm');
    }

    /** Jalali date in Tehran, e.g. «۹ آذر ۱۴۰۵». */
    public static function date(DateTimeInterface|string|null $value): string
    {
        return self::jalali($value, 'd MMMM y');
    }

    public static function jalali(DateTimeInterface|string|null $value, string $pattern): string
    {
        if (blank($value)) {
            return '—';
        }
        $date = $value instanceof CarbonInterface ? $value->copy() : Carbon::parse($value);
        $date = $date->setTimezone(self::TIMEZONE);

        if (class_exists(IntlDateFormatter::class)) {
            $formatter = new IntlDateFormatter('fa_IR@calendar=persian', IntlDateFormatter::NONE, IntlDateFormatter::NONE, self::TIMEZONE, IntlDateFormatter::TRADITIONAL, $pattern);
            $formatted = $formatter->format($date);
            if ($formatted !== false) {
                return $formatted;
            }
        }

        return self::digits($date->format('Y-m-d H:i'));
    }

    /** Start of today in Tehran, expressed in the app timezone (for queries). */
    public static function startOfToday(): Carbon
    {
        return Carbon::now(self::TIMEZONE)->startOfDay()->setTimezone(config('app.timezone'));
    }

    /** Start of the Iranian week (Saturday) in Tehran, in the app timezone. */
    public static function startOfWeek(): Carbon
    {
        return Carbon::now(self::TIMEZONE)->startOfWeek(CarbonInterface::SATURDAY)->setTimezone(config('app.timezone'));
    }

    /** First day of the current Jalali month (00:00 Tehran), in the app timezone. */
    public static function startOfJalaliMonth(): Carbon
    {
        if (class_exists(\IntlCalendar::class)) {
            $calendar = \IntlCalendar::createInstance(self::TIMEZONE, 'fa_IR@calendar=persian');
            if ($calendar) {
                $calendar->set(\IntlCalendar::FIELD_DAY_OF_MONTH, 1);
                $calendar->set(\IntlCalendar::FIELD_HOUR_OF_DAY, 0);
                $calendar->set(\IntlCalendar::FIELD_MINUTE, 0);
                $calendar->set(\IntlCalendar::FIELD_SECOND, 0);
                $calendar->set(\IntlCalendar::FIELD_MILLISECOND, 0);

                return Carbon::createFromTimestamp(intdiv((int) $calendar->getTime(), 1000), config('app.timezone'));
            }
        }

        return Carbon::now(self::TIMEZONE)->startOfMonth()->setTimezone(config('app.timezone'));
    }

    /** 3725 → «۱:۰۲:۰۵» */
    public static function duration(int|string|null $seconds): string
    {
        if ($seconds === null || $seconds === '') {
            return '—';
        }
        $seconds = (int) $seconds;
        $h = intdiv($seconds, 3600);
        $m = intdiv($seconds % 3600, 60);
        $s = $seconds % 60;

        return self::digits($h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s));
    }

    /** bytes → «۱۲٫۴ MB» */
    public static function megabytes(int|string|null $bytes): string
    {
        $mb = ((int) $bytes) / 1048576;

        return self::digits(str_replace('.', '٫', number_format($mb, $mb >= 10 ? 0 : 1, '.', ''))).' MB';
    }

    public static function format(?string $type): string
    {
        return self::FORMATS[$type] ?? (string) $type;
    }
}
