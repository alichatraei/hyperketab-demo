<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Models\Device;
use App\Models\OtpCode;
use App\Services\WordPress\PasswordHasher;
use Illuminate\Support\Facades\Http;

class AuthTest extends ApiTestCase
{
    private function requestCode(string $phone): string
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => $phone])->assertOk()->assertJson(['ttl' => 120]);

        return $this->sms->sent['09121234567'] ?? end($this->sms->sent);
    }

    public function test_otp_login_links_the_existing_website_user_found_by_dina_mobile(): void
    {
        $wpId = $this->wpUser(['user_email' => 'sara@example.com', 'display_name' => 'sara'], [
            'dina_user_mobile' => '9121234567', // stored without the leading zero by the theme
            'first_name' => 'سارا',
            'last_name' => 'محمدی',
        ]);

        $code = $this->requestCode('۰۹۱۲ ۱۲۳ ۴۵۶۷');
        $this->assertMatchesRegularExpression('/^\d{5}$/', $code);
        $this->assertSame(1, OtpCode::count());
        $this->assertNotSame($code, OtpCode::first()->code_hash); // stored hashed

        $res = $this->postJson('/api/v1/auth/verify', [
            'phone' => '+989121234567', 'code' => $code, 'device_id' => 'dev-1', 'device_name' => 'iPhone 15', 'platform' => 'ios',
        ])->assertOk()
            ->assertJsonPath('isNew', false)
            ->assertJsonPath('user.id', 'HK-'.$wpId)
            ->assertJsonPath('user.name', 'سارا محمدی')
            ->assertJsonPath('user.phone', '09121234567')
            ->assertJsonPath('user.email', 'sara@example.com');

        $customer = Customer::where('wp_user_id', $wpId)->firstOrFail();
        $this->assertSame('09121234567', $customer->phone);
        $this->assertSame(1, Customer::count());
        $this->assertTrue(Device::where('customer_id', $customer->id)->where('device_id', 'dev-1')->exists());
        $this->assertSame(1, $this->wp()->table('wp_users')->count()); // nothing created on the website

        $this->withToken($res->json('token'))->getJson('/api/v1/me')
            ->assertOk()->assertJson(['id' => 'HK-'.$wpId, 'phone' => '09121234567']);
    }

    public function test_otp_signup_creates_a_website_customer(): void
    {
        $code = $this->requestCode('09121234567');
        $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $code])
            ->assertOk()->assertJsonPath('isNew', true)->assertJsonPath('user.email', null);

        $user = $this->wp()->table('wp_users')->first();
        $this->assertSame('09121234567@app.hyperketab.com', $user->user_email);
        $this->assertStringStartsWith('$wp$2y$', $user->user_pass);
        $this->assertSame('09121234567', $this->usermeta($user->ID, 'billing_phone'));
        $this->assertSame(['customer' => true], unserialize($this->usermeta($user->ID, 'wp_capabilities')));
        $this->assertSame($user->ID, Customer::first()->wp_user_id);
    }

    public function test_wrong_code_is_rejected(): void
    {
        $code = $this->requestCode('09121234567');
        $wrong = $code === '11111' ? '22222' : '11111';
        $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $wrong])
            ->assertStatus(422)->assertJson(['message' => 'کد واردشده اشتباه است.']);
        $this->assertSame(1, OtpCode::first()->attempts);
        $this->assertSame(0, Customer::count());
    }

    public function test_expired_code_is_rejected(): void
    {
        $code = $this->requestCode('09121234567');
        $this->travel(121)->seconds();
        $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $code])
            ->assertStatus(422)->assertJson(['message' => 'کد تایید منقضی شده است. دوباره کد بگیرید.']);
        $this->assertSame(0, Customer::count());
    }

    public function test_too_many_attempts_burn_the_code(): void
    {
        $code = $this->requestCode('09121234567');
        $wrong = $code === '11111' ? '22222' : '11111';
        for ($i = 1; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $wrong])->assertStatus(422);
        }
        $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $wrong])
            ->assertStatus(429)->assertJson(['message' => 'تعداد تلاش‌های ناموفق زیاد بود. دوباره کد بگیرید.']);
        // even the right code no longer works
        $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $code])
            ->assertStatus(429)->assertJson(['message' => 'تعداد تلاش‌های ناموفق زیاد بود. دوباره کد بگیرید.']);
        $this->assertSame(0, Customer::count());
    }

    public function test_otp_resend_is_limited_and_phone_validated(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '12345'])->assertStatus(422)
            ->assertJson(['message' => 'شماره موبایل معتبر نیست. مثال: ۰۹۱۲۳۴۵۶۷۸۹']);
        $this->requestCode('09121234567');
        $this->postJson('/api/v1/auth/otp', ['phone' => '09121234567'])->assertStatus(429);
    }

    public function test_email_login_with_a_wordpress_68_hash(): void
    {
        // WordPress 6.8 wp_hash_password(): '$wp' . bcrypt(base64(HMAC-SHA384(password, 'wp-sha384')))
        $hash = '$wp'.password_hash(base64_encode(hash_hmac('sha384', 'secret-pass', 'wp-sha384', true)), PASSWORD_BCRYPT);
        $wpId = $this->wpUser(['user_email' => 'Reader@Example.com', 'user_pass' => $hash, 'display_name' => 'خواننده'], ['billing_phone' => '09351112233']);

        $this->postJson('/api/v1/auth/login', ['email' => 'reader@example.com', 'password' => 'wrong-pass'])
            ->assertStatus(422)->assertJson(['message' => 'ایمیل یا رمز عبور اشتباه است.']);

        $this->withHeaders(['X-Device-Id' => 'web-1', 'X-Device-Name' => rawurlencode('لپ‌تاپ · Chrome'), 'X-Platform' => 'web'])
            ->postJson('/api/v1/auth/login', ['email' => 'reader@example.com', 'password' => 'secret-pass'])
            ->assertOk()
            ->assertJsonPath('user.id', 'HK-'.$wpId)
            ->assertJsonPath('user.phone', '09351112233')
            ->assertJsonPath('isNew', false)
            ->assertJsonStructure(['token']);
        $this->assertSame('لپ‌تاپ · Chrome', Device::where('device_id', 'web-1')->value('name')); // header is URL-encoded by the app
    }

    public function test_email_signup_is_off_by_default(): void
    {
        $this->postJson('/api/v1/auth/register', ['name' => 'مینا', 'email' => 'mina@example.com', 'password' => 'abcdef1'])
            ->assertForbidden()->assertJson(['message' => 'ثبت‌نام در اپ با شماره موبایل انجام می‌شود.', 'code' => 'email_signup_disabled']);
        $this->assertSame(0, $this->wp()->table('wp_users')->count());
    }

    public function test_register_creates_a_website_account_once(): void
    {
        config(['hyperketab.auth.email_signup' => true]);
        // the placeholder domain of phone-only accounts can never be claimed
        $this->postJson('/api/v1/auth/register', ['name' => 'مینا', 'email' => '09121234567@App.Hyperketab.com', 'password' => 'abcdef1'])
            ->assertStatus(422);

        $this->postJson('/api/v1/auth/register', ['name' => 'مینا', 'email' => 'mina@example.com', 'password' => 'abcdef1'])
            ->assertCreated()->assertJsonPath('isNew', true)->assertJsonPath('user.email', 'mina@example.com');
        $user = $this->wp()->table('wp_users')->where('user_email', 'mina@example.com')->first();
        $this->assertTrue(app(PasswordHasher::class)->check('abcdef1', $user->user_pass));

        $this->postJson('/api/v1/auth/register', ['name' => 'مینا', 'email' => 'MINA@example.com', 'password' => 'abcdef1'])
            ->assertStatus(422);
        $this->postJson('/api/v1/auth/register', ['name' => 'م', 'email' => 'x@example.com', 'password' => 'abcdef1'])
            ->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['name']]);
    }

    public function test_forgot_password_asks_wordpress_to_send_the_link(): void
    {
        Http::fake(['*' => Http::response('', 302)]);
        $this->wpUser(['user_email' => 'reader@example.com']);

        $this->postJson('/api/v1/auth/forgot', ['email' => 'reader@example.com'])->assertOk()->assertJsonStructure(['message']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/wp-login.php?action=lostpassword') && $r['user_login'] === 'reader@example.com');

        // unknown e-mail: same answer, nothing sent
        $this->postJson('/api/v1/auth/forgot', ['email' => 'nobody@example.com'])->assertOk();
        Http::assertSentCount(1);
    }

    public function test_protected_routes_need_a_token_and_logout_revokes_it(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401)->assertJson(['message' => 'ابتدا وارد حساب کاربری خود شوید.']);

        $customer = $this->customer();
        $token = $customer->createToken('app')->plainTextToken;
        $this->withToken($token)->postJson('/api/v1/auth/logout')->assertOk();
        $this->assertSame(0, $customer->tokens()->count());
    }

    public function test_profile_update_is_mirrored_to_the_website(): void
    {
        $customer = $this->signIn($this->customer(email: 'kian@example.com'));
        // the e-mail is the website login: never changed from the app
        $this->patchJson('/api/v1/me', ['name' => 'کیان تازه', 'email' => 'new@example.com'])
            ->assertStatus(422)->assertJsonPath('code', 'email_change_on_website');
        $this->patchJson('/api/v1/me', ['email' => '09121234567@app.hyperketab.com'])->assertStatus(422);
        $this->assertSame('kian@example.com', $this->wp()->table('wp_users')->where('ID', $customer->wp_user_id)->value('user_email'));
        $this->assertSame('کیان رضایی', $customer->fresh()->name);

        // the name changes; sending back the same e-mail (or none) is fine
        $this->patchJson('/api/v1/me', ['name' => 'کیان تازه', 'email' => 'Kian@Example.com'])
            ->assertOk()->assertJson(['name' => 'کیان تازه', 'email' => 'kian@example.com']);
        $this->patchJson('/api/v1/me', ['name' => 'کیان تازه‌تر', 'email' => null])->assertOk();
        $this->assertSame('کیان تازه‌تر', $this->usermeta($customer->wp_user_id, 'first_name'));
        $this->assertSame('kian@example.com', $this->wp()->table('wp_users')->where('ID', $customer->wp_user_id)->value('user_email'));
    }
}
