<?php

namespace App\Filament\Admin\Resources\Customers\RelationManagers;

use App\Filament\Admin\Resources\Orders\OrderResource;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;

/** the customer's orders — OrderResource's table, view/edit link to the order pages */
class OrdersRelationManager extends RelationManager
{
    protected static string $relationship = 'orders';

    protected static ?string $relatedResource = OrderResource::class;

    protected static ?string $title = 'سفارش‌ها';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedShoppingBag;

    public function isReadOnly(): bool
    {
        return false; // keeps the view/edit-status row actions
    }
}
