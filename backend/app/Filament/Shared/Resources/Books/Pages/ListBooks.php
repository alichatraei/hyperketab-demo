<?php

namespace App\Filament\Shared\Resources\Books\Pages;

use App\Filament\Shared\Resources\Books\BookResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListBooks extends ListRecords
{
    protected static string $resource = BookResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('کتاب جدید'),
        ];
    }
}
