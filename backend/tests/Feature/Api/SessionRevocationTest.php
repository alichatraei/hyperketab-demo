<?php

namespace Tests\Feature\Api;

use App\Models\Customer;
use App\Services\WordPress\PasswordHasher;
use Illuminate\Testing\TestResponse;

/** M7: changing the website password signs the app out; phone-only accounts are never signed out by it. */
class SessionRevocationTest extends ApiTestCase
{
    private function me(string $token): TestResponse
    {
        $this->app['auth']->forgetGuards(); // a fresh request, like the real app

        return $this->withToken($token)->getJson('/api/v1/me');
    }

    private function setPassword(int $wpId, string $password): void
    {
        $this->wp()->table('wp_users')->where('ID', $wpId)->update(['user_pass' => app(PasswordHasher::class)->hash($password)]);
    }

    private function login(string $password, string $device): string
    {
        return $this->postJson('/api/v1/auth/login', ['email' => 'reader@example.com', 'password' => $password, 'device_id' => $device])->assertOk()->json('token');
    }

    public function test_a_website_password_change_revokes_the_apps_tokens(): void
    {
        $wpId = $this->wpUser(['user_email' => 'reader@example.com']);
        $this->setPassword($wpId, 'old-pass');
        $phone = $this->login('old-pass', 'phone');
        $tablet = $this->login('old-pass', 'tablet');
        $this->me($phone)->assertOk();

        // "lost password" on the website (e.g. someone else knew the old one)
        $this->setPassword($wpId, 'new-pass');
        $this->me($phone)->assertOk(); // compared at most every 10 minutes
        $this->travel(11)->minutes();
        $this->me($phone)->assertStatus(401)->assertExactJson(['message' => 'رمز حساب شما تغییر کرده است؛ دوباره وارد شوید.', 'code' => 'session_revoked']);
        $this->assertSame(0, Customer::sole()->tokens()->count());
        $this->me($tablet)->assertStatus(401);

        // signing in with the new password works and stays signed in
        $fresh = $this->login('new-pass', 'phone');
        $this->travel(11)->minutes();
        $this->me($fresh)->assertOk();
    }

    public function test_signing_in_after_a_password_change_drops_the_older_tokens_at_once(): void
    {
        $wpId = $this->wpUser(['user_email' => 'reader@example.com']);
        $this->setPassword($wpId, 'old-pass');
        $old = $this->login('old-pass', 'stolen');
        $this->me($old)->assertOk();

        $this->setPassword($wpId, 'new-pass');
        $new = $this->login('new-pass', 'phone');
        $this->me($old)->assertStatus(401);
        $this->me($new)->assertOk();
        $this->assertSame(1, Customer::sole()->tokens()->count());
    }

    public function test_phone_only_accounts_are_never_signed_out_by_it(): void
    {
        $this->postJson('/api/v1/auth/otp', ['phone' => '09121234567'])->assertOk();
        $token = $this->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $this->sms->sent['09121234567']])
            ->assertOk()->json('token');
        $customer = Customer::sole();
        $this->assertNull($customer->wp_pass_fingerprint);

        $this->setPassword($customer->wp_user_id, 'set-by-a-plugin');
        $this->travel(11)->minutes();
        $this->me($token)->assertOk();

        // an existing site user with an empty password (some SMS-login plugins) likewise
        $wpId = $this->wpUser(['user_email' => 'sms@example.com', 'user_pass' => ''], ['dina_user_mobile' => '09351112233']);
        $this->postJson('/api/v1/auth/otp', ['phone' => '09351112233'])->assertOk();
        $token = $this->postJson('/api/v1/auth/verify', ['phone' => '09351112233', 'code' => $this->sms->sent['09351112233']])->assertOk()->json('token');
        $this->setPassword($wpId, 'whatever');
        $this->travel(11)->minutes();
        $this->me($token)->assertOk();
    }
}
