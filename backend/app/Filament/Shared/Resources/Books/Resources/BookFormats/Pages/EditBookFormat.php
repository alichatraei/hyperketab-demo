<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages;

use App\Filament\Shared\Resources\Books\BookResource;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\BookFormatResource;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\Concerns\HandlesFormatFiles;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Icons\Heroicon;

class EditBookFormat extends EditRecord
{
    use HandlesFormatFiles;

    protected static string $resource = BookFormatResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return $this->pullFormatFiles($data);
    }

    protected function afterSave(): void
    {
        $this->encryptFormatFiles($this->getRecord());
        $this->getRecord()->refresh();
        // the status badges read the record → refill so «فایل رمزنگاری شد · N MB» shows right away
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label('بازگشت به کتاب')
                ->icon(Heroicon::OutlinedArrowUturnRight)
                ->color('gray')
                ->url(fn (): string => BookResource::getUrl('edit', ['record' => $this->getParentRecord()])),
            DeleteAction::make()
                ->successRedirectUrl(fn (): string => BookResource::getUrl('edit', ['record' => $this->getParentRecord()])),
        ];
    }
}
