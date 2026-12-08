<?php

namespace App\Services\Sms;

use App\Filament\Support\Fa;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Campaign SMS: one free text to up to 200 numbers per call, through the Safirak panel's `sms/send` on the
 * advertising line SAFIRAK_BULK_FROM (login codes keep their pattern on the service line, see OtpSender).
 * With SMS_DRIVER=log nothing is sent; the numbers are written to the log (development).
 */
class BulkSms
{
    public const MAX_PER_CALL = 200;

    public function driver(): string
    {
        return (string) config('hyperketab.sms.driver', 'log');
    }

    public function configured(): bool
    {
        return match ($this->driver()) {
            'log' => true,
            'safirak' => (string) config('hyperketab.sms.safirak_token') !== '' && (string) config('hyperketab.campaigns.sms_from') !== '',
            default => false,
        };
    }

    /** why SMS cannot be sent now, in Persian for the panel (null = it can) */
    public function problem(): ?string
    {
        return match (true) {
            $this->configured() => null,
            $this->driver() === 'safirak' => 'خط تبلیغاتی پیامک (SAFIRAK_BULK_FROM) در تنظیمات سرور خالی است.',
            default => 'ارسال پیامک گروهی فقط با پنل صفیرک (SMS_DRIVER=safirak) ممکن است.',
        };
    }

    /**
     * @param  list<string>  $phones  09xxxxxxxxx, at most 200
     * @return array{ok: bool, id: ?string, error: ?string}
     */
    public function send(array $phones, string $text): array
    {
        $phones = array_values(array_slice(array_unique($phones), 0, self::MAX_PER_CALL));
        if ($this->driver() === 'log') {
            Log::info('[sms:log] campaign SMS to '.count($phones).' numbers: '.$text);

            return ['ok' => true, 'id' => 'log', 'error' => null];
        }
        if (! $this->configured()) {
            return ['ok' => false, 'id' => null, 'error' => $this->problem()];
        }
        $cfg = config('hyperketab.sms');
        try {
            $res = OtpSender::safirakRequest($cfg, 'sms/send', [
                'from' => (string) config('hyperketab.campaigns.sms_from'),
                'recipients' => $phones,
                'message' => $text,
                'type' => 0,
            ]);
        } catch (Throwable $e) {
            // the panel may have queued it anyway: never retried automatically (it would charge twice)
            return ['ok' => false, 'id' => null, 'error' => 'پنل پیامک پاسخ نداد: '.mb_substr($e->getMessage(), 0, 160)];
        }
        $status = (int) ($res->json('return.status') ?? $res->json('status'));
        if (! $res->successful() || $status !== 200) {
            return ['ok' => false, 'id' => null, 'error' => 'پنل پیامک: '.($res->json('return.message') ?? $res->json('message') ?? 'HTTP '.$res->status()).' ('.$status.')'];
        }

        return ['ok' => true, 'id' => (string) ($res->json('data.messageid') ?? ''), 'error' => null];
    }

    /** the panel's balance in rial (cached a minute), null when unknown */
    public function credit(): ?int
    {
        if ($this->driver() !== 'safirak' || (string) config('hyperketab.sms.safirak_token') === '') {
            return null;
        }

        return Cache::remember('hk:sms-credit', 60, function (): ?int {
            try {
                $res = OtpSender::safirakRequest(config('hyperketab.sms'), 'my/credit');

                return (int) ($res->json('return.status') ?? $res->json('status')) === 200 ? (int) $res->json('data.credit') : null;
            } catch (Throwable) {
                return null;
            }
        });
    }

    /** SMS parts the text takes: Persian (UCS-2) 70 characters, or 67 per part when longer; Latin-only 160 / 153 */
    public static function parts(string $text): int
    {
        $len = mb_strlen($text);
        if ($len === 0) {
            return 0;
        }
        [$single, $multi] = preg_match('/[^\x00-\x7F]/u', $text) ? [70, 67] : [160, 153];

        return $len <= $single ? 1 : (int) ceil($len / $multi);
    }

    /** inside HK_SMS_HOURS («8-21»: from 08:00 to 20:59) in Tehran time */
    public static function withinHours(?CarbonInterface $now = null): bool
    {
        [$from, $to] = self::hours();
        $hour = (int) ($now ?? now())->copy()->setTimezone(Fa::TIMEZONE)->format('G');

        return $from <= $to ? ($hour >= $from && $hour < $to) : ($hour >= $from || $hour < $to);
    }

    /** @return array{0: int, 1: int} */
    public static function hours(): array
    {
        if (preg_match('/^\s*(\d{1,2})\s*-\s*(\d{1,2})\s*$/', (string) config('hyperketab.campaigns.sms_hours'), $m)) {
            return [min((int) $m[1], 24), min((int) $m[2], 24)];
        }

        return [0, 24];
    }
}
