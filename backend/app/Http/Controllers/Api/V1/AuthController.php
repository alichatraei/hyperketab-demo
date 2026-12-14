<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\V1\Concerns\ReadsDeviceHeaders;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Models\Customer;
use App\Models\PushToken;
use App\Services\CustomerAccounts;
use App\Services\OtpService;
use App\Services\WordPress\UserDirectory;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuthController extends Controller
{
    use ReadsDeviceHeaders;

    private const DEVICE = [
        'device_id' => ['nullable', 'string', 'max:100'],
        'device_name' => ['nullable', 'string', 'max:100'],
        'platform' => ['nullable', 'string', 'max:20'],
    ];

    public function __construct(
        private readonly UserDirectory $users,
        private readonly CustomerAccounts $accounts,
        private readonly OtpService $otp,
    ) {}

    /** POST /auth/otp {phone, any_length?} → {ttl, length} */
    public function otp(Request $request): JsonResponse
    {
        $phone = $this->phone($request);
        $length = OtpService::lengthFor($request);

        return response()->json(['ttl' => $this->otp->issue($phone, $length), 'length' => $length]);
    }

    /**
     * POST /auth/verify {phone, code, device_id?, device_name?, platform?} → {token, user, isNew}
     * Signs in to the website account whose number is verified by the site's SMS login (never one that merely lists
     * it as billing phone); none → a new website customer with this number verified on it. 409 `phone_ambiguous`
     * when several accounts have the number.
     */
    public function verify(Request $request): JsonResponse
    {
        $phone = $this->phone($request);
        $request->validate(['code' => ['required', 'string', 'max:10']] + self::DEVICE);
        $this->otp->verify($phone, (string) $request->input('code'));

        $wp = $this->users->findByPhone($phone);
        $isNew = ! $wp;
        $wp ??= $this->users->create(phone: $phone);

        return $this->session($request, $this->accounts->link($wp, $phone), $isNew);
    }

    /** POST /auth/login {email, password} */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:190'],
            'password' => ['required', 'string', 'max:4096'],
        ] + self::DEVICE);
        $wp = $this->users->checkPassword($data['email'], $data['password']);
        if (! $wp) {
            throw new ApiException('ایمیل یا رمز عبور اشتباه است.', 422);
        }

        return $this->session($request, $this->accounts->link($wp), false);
    }

    /**
     * POST /auth/register {name, email, password} — off unless HK_EMAIL_SIGNUP=true (403): nothing proves the
     * e-mail belongs to the person signing up, so new app accounts sign up with a mobile number instead.
     */
    public function register(Request $request): JsonResponse
    {
        if (! config('hyperketab.auth.email_signup')) {
            throw new ApiException('ثبت‌نام در اپ با شماره موبایل انجام می‌شود.', 403, ['code' => 'email_signup_disabled']);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'email', 'max:100'],
            'password' => ['required', 'string', 'min:6', 'max:200'],
        ] + self::DEVICE);
        if ($this->users->isPlaceholderEmail($data['email'])) {
            throw new ApiException('این ایمیل قابل استفاده نیست.', 422);
        }
        if ($this->users->emailTaken($data['email'])) {
            throw new ApiException('این ایمیل قبلاً ثبت شده است. وارد شوید یا رمز عبور را بازیابی کنید.', 422);
        }
        $wp = $this->users->create(name: $data['name'], email: $data['email'], password: $data['password']);

        return $this->session($request, $this->accounts->link($wp), true, 201);
    }

    /** POST /auth/forgot {email} — WordPress sends the reset link. Same answer whether or not the account exists. */
    public function forgot(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:190']]);
        if ($this->users->findByEmail($data['email'])) {
            $this->users->sendPasswordReset($data['email']);
        }

        return response()->json(['message' => 'اگر این ایمیل در هایپر کتاب ثبت شده باشد، لینک تغییر رمز برایش فرستاده شد.']);
    }

    /** POST /auth/logout */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();
        // a signed-out phone gets no more pushes for this account
        PushToken::forgetDevice($request->user()->id, $this->header($request, 'X-Device-Id', 100));

        return response()->json(['message' => 'از حساب خارج شدید.']);
    }

    private function phone(Request $request): string
    {
        $request->validate(['phone' => ['required', 'string', 'max:30']]);
        $phone = Phone::normalize((string) $request->input('phone'));
        if (! $phone) {
            throw new ApiException('شماره موبایل معتبر نیست. مثال: ۰۹۱۲۳۴۵۶۷۸۹', 422);
        }

        return $phone;
    }

    private function session(Request $request, Customer $customer, bool $isNew, int $status = 200): JsonResponse
    {
        $token = $this->accounts->token(
            $customer,
            $request->input('device_id') ?? $this->header($request, 'X-Device-Id', 100),
            $request->input('device_name') ?? $this->header($request, 'X-Device-Name', 100),
            $request->input('platform') ?? $this->header($request, 'X-Platform', 20),
            $this->isWeb($request) || strtolower((string) $request->input('platform')) === 'web',
        );

        return response()->json([
            'token' => $token,
            'user' => (new CustomerResource($customer))->resolve($request),
            'isNew' => $isNew,
        ], $status);
    }
}
