<?php

namespace Tests\Feature\Api;

/**
 * «Confirm your mobile»: an existing website customer who signs in with e-mail proves a mobile with an SMS code;
 * it becomes the account's verified mobile, so a later phone sign-in finds the same account (and wallet).
 */
class ConfirmPhoneTest extends ApiTestCase
{
    private function emailCustomer(string $billingPhone = '09351112233', array $meta = []): int
    {
        $hash = '$wp'.password_hash(base64_encode(hash_hmac('sha384', 'secret-pass', 'wp-sha384', true)), PASSWORD_BCRYPT);

        return $this->wpUser(['user_email' => 'reader@example.com', 'user_pass' => $hash, 'display_name' => 'خواننده'], ['billing_phone' => $billingPhone] + $meta);
    }

    private function emailLogin(): string
    {
        return (string) $this->postJson('/api/v1/auth/login', ['email' => 'reader@example.com', 'password' => 'secret-pass'])
            ->assertOk()->json('token');
    }

    public function test_email_customer_confirms_a_mobile_and_phone_sign_in_then_finds_the_same_account(): void
    {
        $wpId = $this->emailCustomer();
        $token = $this->emailLogin();
        $auth = ['Authorization' => "Bearer {$token}"];

        // billing phone alone is not a verified mobile
        $this->getJson('/api/v1/me', $auth)->assertOk()->assertJsonPath('phoneVerified', false);

        $this->postJson('/api/v1/me/phone/otp', ['phone' => '۰۹۱۲۷۷۷۸۸۹۹'], $auth)->assertOk()->assertJsonStructure(['ttl']);
        $code = $this->sms->sent['09127778899'];
        $this->postJson('/api/v1/me/phone/verify', ['phone' => '09127778899', 'code' => '00000'], $auth)->assertStatus(422);
        $this->assertNull($this->usermeta($wpId, 'dina_user_mobile'), 'nothing saved on a wrong code');

        $this->postJson('/api/v1/me/phone/verify', ['phone' => '09127778899', 'code' => $code], $auth)
            ->assertOk()->assertJsonPath('phoneVerified', true)->assertJsonPath('phone', '09127778899');
        $this->assertSame('09127778899', $this->usermeta($wpId, 'dina_user_mobile'));
        $this->assertSame('09351112233', $this->usermeta($wpId, 'billing_phone'), 'an existing billing phone is kept');

        // later, signing in by that phone lands in the same website account — not a new, empty one
        $this->postJson('/api/v1/auth/otp', ['phone' => '09127778899']);
        $this->travel(2)->minutes();
        $this->postJson('/api/v1/auth/otp', ['phone' => '09127778899'])->assertOk();
        $this->postJson('/api/v1/auth/verify', ['phone' => '09127778899', 'code' => $this->sms->sent['09127778899']])
            ->assertOk()->assertJsonPath('user.id', 'HK-'.$wpId)->assertJsonPath('isNew', false)->assertJsonPath('user.phoneVerified', true);
    }

    public function test_a_number_verified_on_another_account_is_refused(): void
    {
        $this->emailCustomer();
        $this->wpUser(['user_email' => 'other@example.com'], ['dina_user_mobile' => '09127778899']);
        $auth = ['Authorization' => 'Bearer '.$this->emailLogin()];

        $this->postJson('/api/v1/me/phone/otp', ['phone' => '09127778899'], $auth)
            ->assertStatus(409)->assertJsonPath('code', 'phone_taken');
        $this->assertArrayNotHasKey('09127778899', $this->sms->sent, 'no SMS for a taken number');
    }

    public function test_email_sign_in_of_an_account_with_a_verified_mobile_needs_no_confirmation(): void
    {
        $this->emailCustomer('09351112233', ['dina_user_mobile' => '9121234000']);

        $this->postJson('/api/v1/auth/login', ['email' => 'reader@example.com', 'password' => 'secret-pass'])
            ->assertOk()->assertJsonPath('user.phoneVerified', true)->assertJsonPath('user.phone', '09121234000');
    }

    public function test_requires_sign_in(): void
    {
        $this->postJson('/api/v1/me/phone/otp', ['phone' => '09127778899'])->assertUnauthorized();
    }
}
