<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Book;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Entitlement;
use App\Support\Digits;
use App\Support\Phone;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reading licences for the secure reader (public/reader/reader.js in the app).
 * Owners get the book's content key; anyone may get the separate free-sample key — never the full key.
 * Full licences (and audiobook chapters, see AudioService) register the device: at most
 * hyperketab.reader.max_devices active devices per customer, and a revoked device stays refused until
 * the customer signs in on it again.
 */
class LicenceService
{
    public function __construct(private readonly ReaderCrypto $crypto) {}

    public function issue(Customer $customer, Book $book, ?string $deviceId, ?string $deviceName = null, ?string $platform = null, bool $sample = false): array
    {
        $entitlement = Entitlement::where('customer_id', $customer->id)->where('book_id', $book->id)->where('format', 'ebook')->first();
        // an edition taken off sale (is_active = false) stays readable for the customers who bought it
        $format = $book->formats()->where('type', 'ebook')->first();
        if (! $format || (! $entitlement && ! $format->is_active)) {
            throw new ApiException('این کتاب نسخه الکترونیک ندارد.', 404);
        }
        $deviceId = $this->deviceId($deviceId);

        if (! $sample && ! $entitlement) {
            throw new ApiException('برای خواندن کامل این کتاب ابتدا آن را بخرید. نمونه رایگان در دسترس است.', 403);
        }

        try {
            $key = $sample ? $this->crypto->sampleKey($format) : $this->crypto->key($format);
        } catch (RuntimeException $e) {
            throw new ApiException($e->getMessage(), 404);
        }

        $max = (int) config('hyperketab.reader.max_devices');
        $device = $sample
            ? Device::where('customer_id', $customer->id)->where('device_id', $deviceId)->active()->first()
            : $this->register($customer, $deviceId, $deviceName, $platform, $max);
        $days = (int) config('hyperketab.reader.licence_days');

        return [
            'bookId' => (string) $book->id,
            'title' => $book->title,
            'userId' => 'HK-'.$customer->wp_user_id,
            'phone' => Phone::mask($customer->phone) ?? $this->maskEmail($customer->email),
            'orderId' => $entitlement?->order_id ? DB::table('orders')->where('id', $entitlement->order_id)->value('number') : null,
            'device' => $device?->name ?: ($deviceName ?: ($platform ?: 'دستگاه')),
            'devicesUsed' => Device::where('customer_id', $customer->id)->active()->count(),
            'devicesMax' => $max,
            'expiresAt' => now()->utc()->addDays($days)->format('Y-m-d\TH:i:s\Z'),
            'offlineDays' => $days,
            'allowTextMode' => (bool) $format->allow_text_mode,
            'allowCopy' => false,
            'allowPrint' => false,
            'key' => $key,
        ];
    }

    /**
     * Registers / refreshes the device that receives full content (X-Device-Id …). Throws 422 without a
     * device id, 403 `device_limit` on a device beyond the limit and 403 `device_revoked` for a revoked device.
     */
    public function registerDevice(Customer $customer, ?string $deviceId, ?string $deviceName = null, ?string $platform = null): Device
    {
        return $this->register($customer, $this->deviceId($deviceId), $deviceName, $platform, (int) config('hyperketab.reader.max_devices'));
    }

    /** The trimmed X-Device-Id; 422 when the app did not send one. */
    public function deviceId(?string $deviceId): string
    {
        $deviceId = $deviceId !== null ? trim($deviceId) : '';
        if ($deviceId === '') {
            throw new ApiException('شناسه دستگاه ارسال نشده است. اپ را به‌روز کنید.', 422);
        }

        return $deviceId;
    }

    private function register(Customer $customer, string $deviceId, ?string $name, ?string $platform, int $max): Device
    {
        return DB::transaction(function () use ($customer, $deviceId, $name, $platform, $max) {
            // serialise concurrent registrations of the same customer
            Customer::whereKey($customer->id)->lockForUpdate()->first();
            $device = Device::where('customer_id', $customer->id)->where('device_id', $deviceId)->first();
            $attrs = array_filter(['name' => $name, 'platform' => $platform], fn ($v) => $v !== null && $v !== '') + ['last_seen_at' => now()];

            if ($device && ! $device->revoked_at) {
                $device->update($attrs);

                return $device;
            }
            if ($device && $this->signedInBefore($customer, $device->revoked_at)) {
                // removed in «دستگاه‌های فعال» or by an admin: only a new sign-in on the device brings it back
                throw new ApiException(
                    'دسترسی این دستگاه لغو شده است. برای ادامه، دوباره وارد حساب کاربری خود شوید.',
                    403,
                    ['code' => 'device_revoked'],
                );
            }
            $active = Device::where('customer_id', $customer->id)->active()->count();
            if ($active >= $max) {
                throw new ApiException(
                    'حساب شما روی حداکثر '.Digits::persian($max).' دستگاه فعال است. برای خواندن روی این دستگاه، یکی از دستگاه‌های قبلی را از «دستگاه‌های فعال» حذف کنید.',
                    403,
                    ['code' => 'device_limit', 'devicesMax' => $max],
                );
            }
            if ($device) {
                $device->update($attrs + ['revoked_at' => null]);

                return $device;
            }

            return Device::create(['customer_id' => $customer->id, 'device_id' => $deviceId] + $attrs);
        });
    }

    /** Was the current bearer token issued before $time? (unknown → no) */
    private function signedInBefore(Customer $customer, DateTimeInterface $time): bool
    {
        $issued = $customer->currentAccessToken()?->created_at ?? null;

        return $issued instanceof DateTimeInterface && $issued < $time;
    }

    private function maskEmail(?string $email): string
    {
        if (! $email || ! str_contains($email, '@')) {
            return '';
        }
        [$user, $domain] = explode('@', $email, 2);

        return mb_substr($user, 0, 2).'•••@'.$domain;
    }
}
