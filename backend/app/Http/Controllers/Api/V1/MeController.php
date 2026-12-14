<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Services\OtpService;
use App\Services\WordPress\UserDirectory;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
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

    /**
     * POST /me/phone/otp {phone, any_length?} → {ttl, length} — «confirm your mobile» for accounts signed in by e-mail. Refused (409
     * `phone_taken`) when the number is already the verified mobile of another website account.
     */
    public function phoneOtp(Request $request, UserDirectory $users, OtpService $otp): JsonResponse
    {
        $phone = $this->phone($request);
        $this->ensureNotTaken($users, $phone, $request->user());

        $length = OtpService::lengthFor($request);

        return response()->json(['ttl' => $otp->issue($phone, $length), 'length' => $length]);
    }

    /** POST /me/phone/verify {phone, code} → the customer, now with phoneVerified — and the website account knows the number. */
    public function phoneVerify(Request $request, UserDirectory $users, OtpService $otp): CustomerResource
    {
        $phone = $this->phone($request);
        $request->validate(['code' => ['required', 'string', 'max:10']]);
        $otp->verify($phone, (string) $request->input('code'));
        $customer = $request->user();
        $this->ensureNotTaken($users, $phone, $customer); // again: someone may have verified it meanwhile

        $users->setVerifiedPhone((int) $customer->wp_user_id, $phone);
        $customer->forceFill(['phone' => $phone, 'phone_verified_at' => now()])->save();

        return new CustomerResource($customer);
    }

    private function ensureNotTaken(UserDirectory $users, string $phone, Customer $customer): void
    {
        $owner = $users->findByPhone($phone); // 409 phone_ambiguous when several accounts have it
        if ($owner && (int) $owner['id'] !== (int) $customer->wp_user_id) {
            throw new ApiException(
                'این شماره موبایل به حساب دیگری در سایت هایپر کتاب متصل است. اگر آن حساب مال شماست، با همین شماره وارد شوید؛ برای یکی کردن حساب‌ها با پشتیبانی تماس بگیرید.',
                409,
                ['code' => 'phone_taken'],
            );
        }
    }

    private function phone(Request $request): string
    {
        $request->validate(['phone' => ['required', 'string', 'max:30']]);

        return Phone::normalize((string) $request->input('phone'))
            ?? throw new ApiException('شماره موبایل معتبر نیست. مثال: ۰۹۱۲۳۴۵۶۷۸۹', 422);
    }
}
