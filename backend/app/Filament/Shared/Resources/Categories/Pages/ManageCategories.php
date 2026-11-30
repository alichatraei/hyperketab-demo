<?php

namespace App\Filament\Shared\Resources\Categories\Pages;

use App\Filament\Shared\Resources\Categories\CategoryResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageCategories extends ManageRecords
{
    protected static string $resource = CategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('دسته‌بندی جدید'),
        ];
    }
}
