<?php

namespace App\Filament\Admin\Resources\PackagingTiers\Pages;

use App\Filament\Admin\Pages\ShippingPreview;
use App\Filament\Admin\Resources\PackagingTiers\PackagingTierResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManagePackagingTiers extends ManageRecords
{
    protected static string $resource = PackagingTierResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('پیش‌نمایش محاسبه')
                ->icon(Heroicon::OutlinedCalculator)
                ->color('gray')
                ->url(fn (): string => ShippingPreview::getUrl()),
            CreateAction::make()->label('ردیف جدید'),
        ];
    }
}
