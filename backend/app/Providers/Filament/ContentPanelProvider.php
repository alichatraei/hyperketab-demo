<?php

namespace App\Providers\Filament;

use App\Filament\Content\Widgets\CatalogOverview;
use App\Filament\Support\Nav;
use App\Providers\Filament\Concerns\ConfiguresHyperKetabPanel;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;

/**
 * «مدیریت محتوا» — /content, role = super or content (User::canAccessPanel).
 * The catalogue (books, their formats & files, audio chapters, categories, reviews), the app's home screen and the
 * customers' support tickets.
 */
class ContentPanelProvider extends PanelProvider
{
    use ConfiguresHyperKetabPanel;

    public function panel(Panel $panel): Panel
    {
        return $this->hyperKetab($panel, 'مدیریت محتوا')
            ->id('content')
            ->path('content')
            ->navigationGroups([
                Nav::CATALOG,
                Nav::HOME,
                Nav::SUPPORT,
            ])
            ->discoverResources(in: app_path('Filament/Shared/Resources'), for: 'App\Filament\Shared\Resources')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                AccountWidget::class,
                CatalogOverview::class,
            ]);
    }
}
