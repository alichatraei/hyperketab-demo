<?php

namespace Tests\Feature\Api;

use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Services\OtpService;
use App\Services\WordPress\PasswordHasher;
use Illuminate\Testing\TestResponse;

/** H1: OTP sign-in only links accounts by verified phone keys; and the OTP attempt / volume limits. */
class OtpSecurityTest extends ApiTestCase
{
    private function otpLogin(string $phone): TestResponse
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => $phone])->assertOk();

        return $this->postJson('/api/v1/auth/verify', ['phone' => $phone, 'code' => $this->sms->sent[$phone]]);
    }

    private function wrong(string $phone): string
    {
        return $this->sms->sent[$phone] === '11111' ? '22222' : '11111';
    }

    public function test_otp_login_never_lands_in_an_account_that_only_lists_the_phone_as_billing_phone(): void
    {
        $phone = '09127777777';
        $victim = $this->wpUser(['user_email' => 'victim@example.com'], ['dina_user_mobile' => $phone]);
        $attacker = $this->wpUser(['user_email' => 'attacker@example.com'], ['billing_phone' => $phone]);

        $this->otpLogin($phone)->assertOk()->assertJsonPath('isNew', false)->assertJsonPath('user.id', 'HK-'.$victim);
        $this->assertSame($victim, Customer::sole()->wp_user_id);
        $this->assertNotSame($attacker, Customer::sole()->wp_user_id);
    }

    public function test_a_number_only_in_billing_phone_gets_a_new_account_with_the_number_verified_on_it(): void
    {
        $phone = '09125555555';
        $other = $this->wpUser(['user_email' => 'someone@example.com'], ['billing_phone' => $phone]);

        $id = (int) substr($this->otpLogin($phone)->assertOk()->assertJsonPath('isNew', true)->json('user.id'), 3);
        $this->assertNotSame($other, $id);
        $this->assertSame($phone, $this->usermeta($id, 'dina_user_mobile'));
        $this->assertSame($phone.'@app.hyperketab.com', $this->wp()->table('wp_users')->where('ID', $id)->value('user_email'));

        // next time the verified number finds that new account
        $this->travel(2)->minutes();
        $this->otpLogin($phone)->assertOk()->assertJsonPath('isNew', false)->assertJsonPath('user.id', 'HK-'.$id);
        $this->assertSame(2, $this->wp()->table('wp_users')->count());
    }

    public function test_a_number_verified_on_two_accounts_is_refused(): void
    {
        $phone = '09126666666';
        $this->wpUser(['user_email' => 'a@example.com'], ['dina_user_mobile' => $phone]);
        $this->wpUser(['user_email' => 'b@example.com'], ['digits_phone_no' => '9126666666']);

        $this->otpLogin($phone)->assertStatus(409)
            ->assertJsonPath('code', 'phone_ambiguous')
            ->assertJsonPath('message', 'این شماره موبایل به بیش از یک حساب در سایت هایپر کتاب متصل است. لطفاً با ایمیل و رمز عبور وارد شوید و برای یکی کردن حساب‌ها با پشتیبانی تماس بگیرید.');
        $this->assertSame(0, Customer::count());
        $this->assertSame(2, $this->wp()->table('wp_users')->count());
    }

    public function test_a_phone_copied_from_billing_phone_into_the_app_does_not_link_otp_logins(): void
    {
        // the attacker signs in with e-mail; their site profile lists the victim's number as billing phone
        $phone = '09128888888';
        $attacker = $this->wpUser(
            ['user_email' => 'attacker@example.com', 'user_pass' => app(PasswordHasher::class)->hash('attacker-pass')],
            ['billing_phone' => $phone],
        );
        $this->postJson('/api/v1/auth/login', ['email' => 'attacker@example.com', 'password' => 'attacker-pass'])
            ->assertOk()->assertJsonPath('user.phone', $phone); // shown, not trusted

        $this->otpLogin($phone)->assertOk()->assertJsonPath('isNew', true);
        $this->assertNotSame($attacker, Customer::latest('id')->first()->wp_user_id);
    }

    public function test_apps_that_size_the_code_screen_get_four_digits_and_older_apps_five(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '09121234567', 'any_length' => true])->assertOk()->assertJsonPath('length', 4);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $this->sms->sent['09121234567']);
        $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $this->sms->sent['09121234567']])->assertOk();

        // Android 1.0.6 and older send no any_length: their code screen has 5 boxes
        $this->postJson('/api/v1/auth/otp', ['phone' => '09127654321'])->assertOk()->assertJsonPath('length', 5);
        $this->assertMatchesRegularExpression('/^\d{5}$/', $this->sms->sent['09127654321']);
    }

    public function test_a_code_allows_three_wrong_guesses(): void
    {
        $phone = '09121234567';
        $this->postJson('/api/v1/auth/otp', ['phone' => $phone])->assertOk();
        $this->assertMatchesRegularExpression('/^\d{5}$/', $this->sms->sent[$phone]);
        $this->postJson('/api/v1/auth/verify', ['phone' => $phone, 'code' => $this->wrong($phone)])->assertStatus(422);
        $this->postJson('/api/v1/auth/verify', ['phone' => $phone, 'code' => $this->wrong($phone)])->assertStatus(422);
        $this->postJson('/api/v1/auth/verify', ['phone' => $phone, 'code' => $this->wrong($phone)])->assertStatus(429);
        $this->postJson('/api/v1/auth/verify', ['phone' => $phone, 'code' => $this->sms->sent[$phone]])->assertStatus(429);
        $this->assertSame(0, Customer::count());
    }

    public function test_at_most_eight_codes_per_phone_in_24_hours(): void
    {
        $otp = app(OtpService::class);
        for ($i = 0; $i < 8; $i++) {
            $otp->issue('09121234567');
            $this->travel(61)->seconds();
        }
        try {
            $otp->issue('09121234567');
            $this->fail('a ninth code was sent');
        } catch (ApiException $e) {
            $this->assertSame([429, 'otp_daily_limit'], [$e->status, $e->extra['code']]);
        }
        $otp->issue('09129999999'); // other numbers are not affected

        $this->travel(1)->days();
        $this->assertSame(120, $otp->issue('09121234567'));
    }

    public function test_fifteen_wrong_codes_lock_the_phone_for_24_hours(): void
    {
        $phone = '09121234567';
        $otp = app(OtpService::class);
        $last = null;
        for ($c = 0; $c < 5; $c++) { // 5 codes × 3 wrong guesses
            $otp->issue($phone);
            for ($i = 0; $i < 3; $i++) {
                try {
                    $otp->verify($phone, $this->wrong($phone));
                } catch (ApiException $e) {
                    $last = $e;
                }
            }
            $this->travel(61)->seconds();
        }
        $this->assertSame([429, 'otp_locked'], [$last->status, $last->extra['code']]);

        // locked: no new code is sent…
        $this->postJson('/api/v1/auth/otp', ['phone' => $phone])->assertStatus(429)->assertJsonPath('code', 'otp_locked');
        $this->travel(23)->hours();
        try {
            $otp->issue($phone);
            $this->fail('the phone was unlocked too early');
        } catch (ApiException $e) {
            $this->assertSame('otp_locked', $e->extra['code']);
        }

        // …until 24 hours after the 15th wrong guess
        $this->travel(2)->hours();
        $this->otpLogin($phone)->assertOk();
    }

    public function test_a_used_code_cannot_sign_in_twice(): void
    {
        $phone = '09121234567';
        $this->otpLogin($phone)->assertOk();
        $this->postJson('/api/v1/auth/verify', ['phone' => $phone, 'code' => $this->sms->sent[$phone]])
            ->assertStatus(422)->assertJson(['message' => 'کد تایید منقضی شده است. دوباره کد بگیرید.']);
    }
}
