<?php

namespace App\Filament\Shared\Resources\Books\Pages;

use App\Filament\Shared\Resources\Books\BookResource;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/** Tabs: «اطلاعات» (the book form) + «نسخه‌ها» (FormatsRelationManager). */
class EditBook extends EditRecord
{
    protected static string $resource = BookResource::class;

    public function hasCombinedRelationManagerTabsWithContent(): bool
    {
        return true;
    }

    public function getContentTabLabel(): ?string
    {
        return 'اطلاعات';
    }

    public function getContentTabIcon(): string|BackedEnum|Htmlable|null
    {
        return Heroicon::OutlinedInformationCircle;
    }

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
        ];
    }
}
