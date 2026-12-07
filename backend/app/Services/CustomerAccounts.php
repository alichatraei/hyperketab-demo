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
        // $phone is given only after an SMS code proved it (OTP sign-in); otherwise use the account's verified mobile
        $verified = Phone::normalize($phone) ?? $this->users->verifiedPhone((int) $wp['id']);
        $customer->fill([
            'name' => $wp['name'] ?: $customer->name,
            'email' => $wp['email'] ?: $customer->email,
            'phone' => $verified ?? $wp['phone'] ?? $customer->phone,
            'last_login_at' => now(),
        ]);
        $customer->forceFill(['phone_verified_at' => $verified ? ($customer->phone_verified_at ?? now()) : null])->save();

        return $customer;
    }

    /**
     * A new bearer token. With a device id the token is named after it, so removing the device in
     * «دستگاه‌های فعال» also signs that device out. Tokens for the web app carry the ability 'web' only.
     *
     * Remembers a fingerprint of the website password (see RevokeOnPasswordChange). When it differs from the one
     * remembered at the previous sign-in, the password was changed since: the older tokens are deleted first.
     */
    public function token(Customer $customer, ?string $deviceId = null, ?string $deviceName = null, ?string $platform = null, bool $web = false): string
    {
        $fingerprint = $this->users->passwordFingerprint((int) $customer->wp_user_id);
        if ($fingerprint !== null && $customer->wp_pass_fingerprint !== null && ! hash_equals($customer->wp_pass_fingerprint, $fingerprint)) {
            $customer->tokens()->delete();
        }
        $customer->forceFill(['wp_pass_fingerprint' => $fingerprint])->save();

        if ($deviceId) {
            $this->touchDevice($customer, $deviceId, $deviceName, $platform);
        }

        // a web app token can never fetch a book's key or whole file, whatever headers it is sent with
        return $customer->createToken($deviceId ? 'device:'.$deviceId : 'app', $web ? ['web'] : ['*'])->plainTextToken;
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
