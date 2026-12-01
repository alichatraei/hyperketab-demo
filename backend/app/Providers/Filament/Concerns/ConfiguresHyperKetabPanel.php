<?php

namespace App\Providers\Filament\Concerns;

use App\Support\ProductionGuard;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Look & behaviour shared by «مدیریت کل» (/admin) and «مدیریت محتوا» (/content):
 * brand «هایپر کتاب», primary #C02E2C, self-hosted Vazirmatn (public/fonts/vazirmatn), Persian UI
 * (RTL comes from Filament's fa translations when APP_LOCALE=fa).
 */
trait ConfiguresHyperKetabPanel
{
    public const BRAND = 'هایپر کتاب';

    public const PRIMARY = '#C02E2C';

    protected function hyperKetab(Panel $panel, string $title): Panel
    {
        return $panel
            ->login()
            ->brandName(self::BRAND.' · '.$title)
            ->colors([
                'primary' => Color::hex(self::PRIMARY),
                'gray' => Color::Zinc,
            ])
            ->font('Vazirmatn', url: fn (): string => asset('fonts/vazirmatn/vazirmatn.css'), provider: LocalFontProvider::class)
            ->sidebarCollapsibleOnDesktop()
            // HK_ALLOW_SANDBOX=true in production: a red banner on every panel page, login included
            ->renderHook(PanelsRenderHook::BODY_START, fn (): HtmlString => new HtmlString(ProductionGuard::sandboxActive()
                ? '<div role="alert" style="position:sticky;top:0;z-index:60;background:#dc2626;color:#fff;text-align:center;padding:.5rem 1rem;font-weight:700">'.e(ProductionGuard::banner()).'</div>'
                : ''))
            ->unsavedChangesAlerts()
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
