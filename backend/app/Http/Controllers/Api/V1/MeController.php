<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Services\WordPress\UserDirectory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class MeController extends Controller
{
    /** GET /me */
    public function show(Request $request): CustomerResource
    {
        return new CustomerResource($request->user());
    }

    /**
     * PATCH /me {name?} — also updates the website account. The e-mail is not changed from the app (nothing would
     * verify the new address, and it is the website login): sending a different one is 422; the same one is ignored.
     */
    public function update(Request $request, UserDirectory $users): CustomerResource
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'email' => ['sometimes', 'nullable', 'string', 'max:190'],
        ]);
        $customer = $request->user();
        $email = isset($data['email']) ? Str::lower(trim((string) $data['email'])) : '';
        if ($email !== '' && ($users->isPlaceholderEmail($email) || $email !== Str::lower((string) $customer->email))) {
            throw new ApiException('ایمیل حساب را فقط از بخش «حساب کاربری» سایت هایپر کتاب می‌توانید تغییر دهید.', 422, ['code' => 'email_change_on_website']);
        }
        $name = isset($data['name']) ? trim($data['name']) : null;
        if ($name) {
            $users->update($customer->wp_user_id, $name, null);
            $customer->update(['name' => $name]);
        }

        return new CustomerResource($customer);
    }
}
