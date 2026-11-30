<?php

namespace App\Filament\Admin\Widgets;

use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Support\Columns;
use App\Models\Order;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget;

/** Last orders on the «مدیریت کل» dashboard. */
class LatestOrders extends TableWidget
{
    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'آخرین سفارش‌ها';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Order::query()->with('customer')->latest())
            ->defaultPaginationPageOption(5)
            ->paginated([5])
            ->recordUrl(fn (Order $record): string => OrderResource::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('هنوز سفارشی ثبت نشده است')
            ->columns([
                TextColumn::make('number')->label('شماره'),
                TextColumn::make('customer.name')
                    ->label('مشتری')
                    ->placeholder('بی‌نام')
                    ->description(fn (Order $record): ?string => $record->customer?->phone),
                Columns::toman('total', 'مبلغ')->sortable(false),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => OrderResource::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => OrderResource::STATUS_COLORS[$state] ?? 'gray'),
                Columns::dateTime('created_at', 'ثبت')->sortable(false),
            ]);
    }
}
