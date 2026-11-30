<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Payments\PaymentResource;
use App\Filament\Support\Fa;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Dashboard numbers of «مدیریت کل». Days/weeks/months follow Tehran time and the Jalali calendar. */
class StoreOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected function getColumns(): int|array
    {
        return ['sm' => 2, 'xl' => 4];
    }

    protected function getStats(): array
    {
        $paidToday = Order::query()->whereNotNull('paid_at')->where('paid_at', '>=', Fa::startOfToday());
        $todayCount = (clone $paidToday)->count();
        $todayRevenue = (int) (clone $paidToday)->sum('total');

        $pendingPrint = OrderResource::scopePrint(Order::query()->whereIn('status', ['paid', 'processing']))->count();

        $newCustomers = Customer::query()->where('created_at', '>=', Fa::startOfWeek())->count();

        $topups = Payment::query()
            ->where('kind', 'topup')
            ->where('status', 'paid')
            ->where('created_at', '>=', Fa::startOfJalaliMonth());
        $topupSum = (int) (clone $topups)->sum('amount');
        $topupCount = (clone $topups)->count();

        return [
            Stat::make('سفارش‌های پرداخت‌شده امروز', Fa::number($todayCount))
                ->description('درآمد امروز: '.Fa::toman($todayRevenue))
                ->descriptionIcon(Heroicon::OutlinedBanknotes)
                ->color('success')
                ->url(OrderResource::getUrl('index')),
            Stat::make('سفارش چاپی در انتظار ارسال', Fa::number($pendingPrint))
                ->description('پرداخت‌شده یا در حال آماده‌سازی')
                ->descriptionIcon(Heroicon::OutlinedTruck)
                ->color($pendingPrint > 0 ? 'warning' : 'gray')
                ->url(OrderResource::getUrl('index', ['tab' => 'todo'])),
            Stat::make('مشتریان جدید این هفته', Fa::number($newCustomers))
                ->description('از شنبه')
                ->descriptionIcon(Heroicon::OutlinedUserPlus)
                ->color('info')
                ->url(CustomerResource::getUrl('index')),
            Stat::make('شارژ کیف پول این ماه', Fa::toman($topupSum))
                ->description(Fa::number($topupCount).' پرداخت موفق از ابتدای ماه')
                ->descriptionIcon(Heroicon::OutlinedWallet)
                ->color('primary')
                ->url(PaymentResource::getUrl('index')),
        ];
    }
}
