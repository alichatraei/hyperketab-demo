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

    /** PATCH /me {name?, email?} — also updates the website account */
    public function update(Request $request, UserDirectory $users): CustomerResource
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'min:2', 'max:100'],
            'email' => ['sometimes', 'nullable', 'email', 'max:100'],
        ]);
        $customer = $request->user();
        $name = isset($data['name']) ? trim($data['name']) : null;
        $email = ! empty($data['email']) ? Str::lower(trim($data['email'])) : null;
        if ($email === Str::lower((string) $customer->email)) {
            $email = null;
        }
        if ($email && $users->emailTaken($email, $customer->wp_user_id)) {
            throw new ApiException('این ایمیل برای حساب دیگری ثبت شده است.', 422);
        }
        if ($name || $email) {
            $users->update($customer->wp_user_id, $name, $email);
            $customer->update(array_filter(['name' => $name, 'email' => $email]));
        }

        return new CustomerResource($customer);
    }
}
