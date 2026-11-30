<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\Device;
use App\Services\WordPress\UserDirectory;
use App\Support\Phone;

/** Links website (WordPress) users to app customers and issues their Sanctum tokens. */
class CustomerAccounts
{
    public function __construct(private readonly UserDirectory $users) {}

    /** @param array{id:int,name:?string,email:?string,phone:?string} $wp */
    public function link(array $wp, ?string $phone = null): Customer
    {
        $customer = Customer::firstOrNew(['wp_user_id' => $wp['id']]);
        $customer->fill([
            'name' => $wp['name'] ?: $customer->name,
            'email' => $wp['email'] ?: $customer->email,
            'phone' => Phone::normalize($phone) ?? $wp['phone'] ?? $customer->phone,
            'last_login_at' => now(),
        ])->save();

        return $customer;
    }

    /**
     * A new bearer token. With a device id the token is named after it, so removing the device in
     * «دستگاه‌های فعال» also signs that device out.
     */
    public function token(Customer $customer, ?string $deviceId = null, ?string $deviceName = null, ?string $platform = null): string
    {
        if ($deviceId) {
            $this->touchDevice($customer, $deviceId, $deviceName, $platform);
        }

        return $customer->createToken($deviceId ? 'device:'.$deviceId : 'app')->plainTextToken;
    }

    /** Records a device at login if there is room; the reading licence enforces the limit strictly. */
    private function touchDevice(Customer $customer, string $deviceId, ?string $name, ?string $platform): void
    {
        $device = Device::where('customer_id', $customer->id)->where('device_id', $deviceId)->first();
        $attrs = array_filter(['name' => $name, 'platform' => $platform], fn ($v) => $v !== null && $v !== '') + ['last_seen_at' => now()];
        if ($device && ! $device->revoked_at) {
            $device->update($attrs);

            return;
        }
        $active = Device::where('customer_id', $customer->id)->active()->count();
        if ($active >= (int) config('hyperketab.reader.max_devices')) {
            return;
        }
        $device ? $device->update($attrs + ['revoked_at' => null]) : Device::create(['customer_id' => $customer->id, 'device_id' => $deviceId] + $attrs);
    }

    public function publicEmail(?string $email): ?string
    {
        return $this->users->isPlaceholderEmail($email) ? null : $email;
    }
}
