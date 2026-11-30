<?php

namespace App\Filament\Shared\Resources\Reviews\Pages;

use App\Filament\Shared\Resources\Reviews\ReviewResource;
use Filament\Resources\Pages\ListRecords;

class ListReviews extends ListRecords
{
    protected static string $resource = ReviewResource::class;
}
