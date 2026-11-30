<?php

namespace Tests\Feature\Panels;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MakeAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_first_super_admin(): void
    {
        $this->artisan('hk:make-admin', ['email' => 'Admin@HyperKetab.com', '--name' => 'مدیر'])
            ->expectsQuestion('رمز عبور (حداقل ۸ کاراکتر)', 'secret-pass')
            ->expectsQuestion('تکرار رمز عبور', 'secret-pass')
            ->assertSuccessful();

        $user = User::where('email', 'admin@hyperketab.com')->firstOrFail();
        $this->assertSame('super', $user->role);
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check('secret-pass', $user->password));

        $this->actingAs($user)->get('/admin')->assertOk();
    }

    public function test_content_role_and_validation(): void
    {
        $this->artisan('hk:make-admin', ['email' => 'editor@hyperketab.com', '--role' => 'content'])
            ->expectsQuestion('رمز عبور (حداقل ۸ کاراکتر)', 'editor-pass')
            ->expectsQuestion('تکرار رمز عبور', 'editor-pass')
            ->assertSuccessful();
        $this->assertSame('content', User::where('email', 'editor@hyperketab.com')->value('role'));

        $this->artisan('hk:make-admin', ['email' => 'x@hyperketab.com', '--role' => 'owner'])->assertFailed();
        $this->artisan('hk:make-admin', ['email' => 'y@hyperketab.com'])
            ->expectsQuestion('رمز عبور (حداقل ۸ کاراکتر)', 'short')
            ->assertFailed();
        $this->assertDatabaseMissing('users', ['email' => 'y@hyperketab.com']);
    }
}
