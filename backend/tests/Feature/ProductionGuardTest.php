<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Support\ProductionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

/** M8: production refuses sandbox / development settings unless HK_ALLOW_SANDBOX=true. */
class ProductionGuardTest extends TestCase
{
    use RefreshDatabase;

    private const SAFE = [
        'app.debug' => false,
        'hyperketab.woocommerce.fake' => false,
        'hyperketab.wallet.driver' => 'terawallet_api',
        'hyperketab.sms.driver' => 'kavenegar',
        'hyperketab.zibal.merchant' => 'a1b2c3d4e5',
        'hyperketab.allow_sandbox' => false,
    ];

    private array $argv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->argv = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = ['artisan', 'serve'];
    }

    protected function tearDown(): void
    {
        $_SERVER['argv'] = $this->argv;
        $this->app['env'] = 'testing';
        parent::tearDown();
    }

    private function production(array $config = []): void
    {
        $this->app['env'] = 'production';
        config($config + self::SAFE);
    }

    private function boot(): void
    {
        (new AppServiceProvider($this->app))->boot();
    }

    public function test_production_with_real_settings_boots(): void
    {
        $this->production();
        $this->boot();
        $this->assertFalse(ProductionGuard::sandboxActive());
        $this->assertSame([], ProductionGuard::problems());
    }

    public function test_production_refuses_each_sandbox_setting(): void
    {
        $cases = [
            'APP_DEBUG' => ['app.debug' => true],
            'WC_FAKE' => ['hyperketab.woocommerce.fake' => true],
            'WALLET_DRIVER=fake' => ['hyperketab.wallet.driver' => 'fake'],
            'SMS_DRIVER=log' => ['hyperketab.sms.driver' => 'log'],
            'ZIBAL_MERCHANT=zibal' => ['hyperketab.zibal.merchant' => 'zibal'],
        ];
        foreach ($cases as $name => $config) {
            $this->production($config);
            try {
                $this->boot();
                $this->fail("{$name} was accepted in production");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($name, $e->getMessage());
                $this->assertStringContainsString('HK_ALLOW_SANDBOX', $e->getMessage());
            }
        }

        // all at once: one message listing every problem
        $this->production(array_merge(...array_values($cases)));
        try {
            $this->boot();
            $this->fail('sandbox settings were accepted in production');
        } catch (RuntimeException $e) {
            foreach (array_keys($cases) as $name) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
    }

    public function test_config_and_key_commands_still_run_so_the_settings_can_be_fixed(): void
    {
        $this->production(['hyperketab.zibal.merchant' => 'zibal']);
        foreach (['config:cache', 'config:clear', 'key:generate'] as $command) {
            $_SERVER['argv'] = ['artisan', $command];
            ProductionGuard::check($this->app);
        }
        $_SERVER['argv'] = ['artisan', 'migrate'];
        $this->expectException(RuntimeException::class);
        ProductionGuard::check($this->app);
    }

    public function test_allowed_sandbox_boots_with_a_warning_and_a_red_banner_in_both_panels(): void
    {
        Log::spy();
        $this->production(['hyperketab.zibal.merchant' => 'zibal', 'hyperketab.sms.driver' => 'log', 'hyperketab.allow_sandbox' => true]);
        $this->boot();

        $this->assertTrue(ProductionGuard::sandboxActive());
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'HK_ALLOW_SANDBOX'))->once();
        $this->get('/admin/login')->assertOk()->assertSee('حالت آزمایشی: پرداخت‌ها واقعی نیستند، کد ورود پیامک نمی‌شود');
        $this->get('/content/login')->assertOk()->assertSee('حالت آزمایشی: پرداخت‌ها واقعی نیستند');
    }

    public function test_with_a_real_merchant_the_banner_no_longer_says_payments_are_not_real(): void
    {
        $this->production(['hyperketab.zibal.merchant' => 'real-merchant-code', 'hyperketab.sms.driver' => 'log', 'hyperketab.allow_sandbox' => true]);
        $this->boot();

        $this->get('/admin/login')->assertOk()
            ->assertSee('کد ورود پیامک نمی‌شود')
            ->assertDontSee('پرداخت‌ها واقعی نیستند');
    }

    public function test_no_banner_outside_sandbox_mode(): void
    {
        $this->boot();
        $this->get('/admin/login')->assertOk()->assertDontSee('حالت آزمایشی');
    }
}
