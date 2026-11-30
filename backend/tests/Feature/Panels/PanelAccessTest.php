<?php

namespace Tests\Feature\Panels;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «مدیریت کل» (/admin) is for role=super only; «مدیریت محتوا» (/content) for super + content. */
class PanelAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_panel_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/books')->assertRedirect('/admin/login');
        $this->get('/content')->assertRedirect('/content/login');
        $this->get('/content/books')->assertRedirect('/content/login');

        $this->get('/admin/login')->assertOk()->assertSee('هایپر کتاب');
        $this->get('/content/login')->assertOk()->assertSee('مدیریت محتوا');
    }

    public function test_super_admin_can_open_both_panels(): void
    {
        $this->actingAs(User::factory()->super()->create());

        foreach (['/admin', '/admin/books', '/admin/shipping-offers', '/admin/customers', '/content', '/content/books'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_content_admin_only_gets_the_content_panel(): void
    {
        $this->actingAs(User::factory()->content()->create());

        $this->get('/admin')->assertForbidden();
        $this->get('/admin/books')->assertForbidden();
        $this->get('/admin/customers')->assertForbidden();

        $this->get('/content')->assertOk();
        $this->get('/content/books')->assertOk();
        $this->get('/content/categories')->assertOk();
        $this->get('/content/customers')->assertNotFound();
    }

    public function test_inactive_admin_is_refused(): void
    {
        $this->actingAs(User::factory()->super()->inactive()->create());

        $this->get('/admin')->assertForbidden();
        $this->get('/content')->assertForbidden();
    }

    public function test_panels_are_persian_and_rtl(): void
    {
        $this->actingAs(User::factory()->super()->create());

        $this->get('/admin/books')
            ->assertOk()
            ->assertSee('dir="rtl"', false)
            ->assertSee('Vazirmatn')
            ->assertSee('کتاب‌ها');
    }
}
