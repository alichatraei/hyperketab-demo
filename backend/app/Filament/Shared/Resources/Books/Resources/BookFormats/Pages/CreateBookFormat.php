<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages;

use App\Filament\Shared\Resources\Books\BookResource;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\BookFormatResource;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\Concerns\HandlesFormatFiles;
use Filament\Resources\Pages\CreateRecord;

class CreateBookFormat extends CreateRecord
{
    use HandlesFormatFiles;

    protected static string $resource = BookFormatResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return $this->pullFormatFiles($data);
    }

    protected function afterCreate(): void
    {
        $this->encryptFormatFiles($this->getRecord());
    }

    /** audio → stay on the format to add chapters; ebook / print → back to the book's «نسخه‌ها» tab */
    protected function getRedirectUrl(): string
    {
        if ($this->getRecord()->type === 'audio') {
            return BookFormatResource::getUrl('edit', ['record' => $this->getRecord(), 'book' => $this->getParentRecord()]);
        }

        return BookResource::getUrl('edit', ['record' => $this->getParentRecord()]);
    }
}
