<?php

namespace App\Http\Resources;

use App\Models\Customer;
use App\Services\CustomerAccounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The app's ApiUser {id,name,phone,email}. id = "HK-{WordPress user id}"; placeholder e-mails of
 * phone-only accounts are hidden.
 *
 * @mixin Customer
 */
class CustomerResource extends JsonResource
{
    /** single objects are returned bare; lists keep {data: […]} */
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => 'HK-'.$this->wp_user_id,
            'name' => (string) $this->name,
            'phone' => $this->phone,
            // false → the app asks to confirm the mobile, so phone sign-ins find this same account and wallet
            'phoneVerified' => $this->phone_verified_at !== null,
            'email' => app(CustomerAccounts::class)->publicEmail($this->email),
        ];
    }
}
