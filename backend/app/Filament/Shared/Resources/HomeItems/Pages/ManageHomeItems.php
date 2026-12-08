<?php

namespace App\Filament\Shared\Resources\HomeItems\Pages;

use App\Filament\Shared\Resources\HomeItems\HomeItemResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageHomeItems extends ManageRecords
{
    protected static string $resource = HomeItemResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('بنر یا ردیف جدید'),
        ];
    }
}
