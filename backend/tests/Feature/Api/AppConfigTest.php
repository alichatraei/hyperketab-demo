<?php

namespace Tests\Feature\Api;

use App\Filament\Admin\Pages\AppSettings;
use App\Models\User;
use App\Support\Settings;
use Filament\Facades\Filament;
use Livewire\Livewire;

class AppConfigTest extends ApiTestCase
{
    public function test_defaults_when_nothing_is_set(): void
    {
        $res = $this->getJson('/api/v1/app/config')->assertOk()->assertExactJson([
            'support' => ['phone' => null, 'email' => null, 'hours' => null, 'telegram' => null, 'whatsapp' => null],
            'faq' => [],
            'invite' => ['enabled' => false],
            'push' => ['webKey' => null],
        ]);
        $this->assertStringContainsString('public', $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', $res->headers->get('Cache-Control'));
    }

    public function test_values_saved_with_the_settings_helper(): void
    {
        $this->getJson('/api/v1/app/config')->assertJsonPath('support.phone', null); // warms the cache

        Settings::setMany([
            'support.phone' => '021-12345678',
            'support.email' => 'support@hyperketab.com',
            'support.hours' => 'شنبه تا پنجشنبه ۹ تا ۱۸',
            'support.telegram' => 'https://t.me/hyperketab',
            'faq' => [['q' => 'کتاب‌ها را کجا ببینم؟', 'a' => 'در بخش کتابخانه.'], ['q' => '', 'a' => 'بی‌پرسش نمایش داده نمی‌شود']],
        ]);
        Settings::set('invite.enabled', true);
        $this->assertSame('021-12345678', Settings::get('support.phone'));
        $this->assertSame('fallback', Settings::get('missing', 'fallback'));

        $this->getJson('/api/v1/app/config')->assertOk()->assertExactJson([
            'support' => ['phone' => '021-12345678', 'email' => 'support@hyperketab.com', 'hours' => 'شنبه تا پنجشنبه ۹ تا ۱۸', 'telegram' => 'https://t.me/hyperketab', 'whatsapp' => null],
            'faq' => [['q' => 'کتاب‌ها را کجا ببینم؟', 'a' => 'در بخش کتابخانه.']],
            'invite' => ['enabled' => true],
            'push' => ['webKey' => null],
        ]);
    }

    public function test_settings_page_is_for_super_admins_and_saves(): void
    {
        $this->actingAs(User::factory()->content()->create());
        $this->get('/admin/app-settings')->assertForbidden();

        $this->actingAs(User::factory()->super()->create());
        Settings::setMany(['support.email' => 'old@hyperketab.com', 'faq' => [['q' => 'پرسش قدیمی', 'a' => 'پاسخ قدیمی']]]);
        $this->get('/admin/app-settings')->assertOk()->assertSee('تنظیمات اپ')->assertSee('برنامه دعوت از دوستان')
            ->assertSee('old@hyperketab.com')->assertSee('پرسش قدیمی');
        $this->getJson('/api/v1/app/config')->assertJsonPath('support.email', 'old@hyperketab.com');

        Filament::setCurrentPanel('admin');
        Livewire::test(AppSettings::class)
            ->assertFormSet(['email' => 'old@hyperketab.com', 'invite_enabled' => false])
            ->fillForm([
                'phone' => ' ۰۲۱-۰۰۰۰۰۰۰۰ ',
                'email' => 'help@hyperketab.com',
                'hours' => '',
                'telegram' => 'https://t.me/hyperketab',
                'whatsapp' => 'not a link',
                'faq' => [['q' => 'ارسال چند روز طول می‌کشد؟', 'a' => 'دو تا پنج روز کاری.']],
                'invite_enabled' => true,
            ])
            ->call('save')
            ->assertHasFormErrors(['whatsapp'])
            ->fillForm(['whatsapp' => ''])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('تنظیمات اپ ذخیره شد');

        $this->getJson('/api/v1/app/config')->assertOk()->assertExactJson([
            'support' => ['phone' => '021-00000000', 'email' => 'help@hyperketab.com', 'hours' => null, 'telegram' => 'https://t.me/hyperketab', 'whatsapp' => null],
            'faq' => [['q' => 'ارسال چند روز طول می‌کشد؟', 'a' => 'دو تا پنج روز کاری.']],
            'invite' => ['enabled' => true],
            'push' => ['webKey' => null],
        ]);
    }
}
