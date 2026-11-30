<?php

namespace App\Filament\Admin\Resources\Customers\RelationManagers;

use App\Filament\Admin\Resources\Devices\DeviceResource;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;

/** the customer's reader devices — DeviceResource's table with the «لغو دسترسی» action */
class DevicesRelationManager extends RelationManager
{
    protected static string $relationship = 'devices';

    protected static ?string $relatedResource = DeviceResource::class;

    protected static ?string $title = 'دستگاه‌ها';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedDevicePhoneMobile;

    public function isReadOnly(): bool
    {
        return false;
    }
}
