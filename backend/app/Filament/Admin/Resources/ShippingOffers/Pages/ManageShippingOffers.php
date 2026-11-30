<?php

namespace App\Filament\Admin\Resources\ShippingOffers\Pages;

use App\Filament\Admin\Pages\ShippingPreview;
use App\Filament\Admin\Resources\ShippingOffers\ShippingOfferResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Icons\Heroicon;

class ManageShippingOffers extends ManageRecords
{
    protected static string $resource = ShippingOfferResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')
                ->label('پیش‌نمایش محاسبه')
                ->icon(Heroicon::OutlinedCalculator)
                ->color('gray')
                ->url(fn (): string => ShippingPreview::getUrl()),
            CreateAction::make()->label('پیشنهاد جدید'),
        ];
    }
}
