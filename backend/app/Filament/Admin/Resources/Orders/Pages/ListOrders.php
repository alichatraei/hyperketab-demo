<?php

namespace App\Filament\Admin\Resources\Orders\Pages;

use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Support\Fa;
use App\Models\Order;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    public function getTabs(): array
    {
        $count = fn (array $statuses): string => Fa::digits(Order::query()->whereIn('status', $statuses)->count());

        return [
            'all' => Tab::make('همه'),
            'todo' => Tab::make('در انتظار ارسال')
                ->badge($count(['paid', 'processing']))
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['paid', 'processing'])),
            'shipped' => Tab::make('ارسال‌شده')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'shipped')),
            'done' => Tab::make('تحویل‌شده')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'delivered')),
            'problem' => Tab::make('لغو / مرجوعی / ناموفق')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['cancelled', 'returned', 'failed'])),
        ];
    }
}
