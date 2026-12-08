<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Widgets\LatestOrders;
use App\Filament\Admin\Widgets\StoreOverview;
use App\Filament\Support\Nav;
use App\Providers\Filament\Concerns\ConfiguresHyperKetabPanel;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Widgets\AccountWidget;

/**
 * «مدیریت کل» — /admin, role = super only (User::canAccessPanel).
 * Catalogue (shared with the content panel) + sales, customers & wallet, group messages (push/SMS), support,
 * shipping rules, panel users.
 */
class AdminPanelProvider extends PanelProvider
{
    use ConfiguresHyperKetabPanel;

    public function panel(Panel $panel): Panel
    {
        return $this->hyperKetab($panel, 'مدیریت کل')
            ->default()
            ->id('admin')
            ->path('admin')
            ->navigationGroups([
                Nav::CATALOG,
                Nav::HOME,
                Nav::SALES,
                Nav::MESSAGES,
                Nav::SUPPORT,
                Nav::SHIPPING,
                Nav::SYSTEM,
            ])
            ->discoverResources(in: app_path('Filament/Shared/Resources'), for: 'App\Filament\Shared\Resources')
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\Filament\Admin\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\Filament\Admin\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                AccountWidget::class,
                StoreOverview::class,
                LatestOrders::class,
            ]);
    }
}
