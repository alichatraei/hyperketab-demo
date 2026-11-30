<?php

namespace App\Filament\Admin\Resources\Tickets\Pages;

use App\Filament\Admin\Resources\Tickets\TicketResource;
use Filament\Resources\Pages\EditRecord;

class EditTicket extends EditRecord
{
    protected static string $resource = TicketResource::class;

    protected static ?string $title = 'پاسخ به تیکت';

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // answering an open ticket marks it answered (unless the admin picked another status)
        if (filled($data['answer'] ?? null) && ($data['status'] ?? null) === 'open' && $this->getRecord()->status === 'open') {
            $data['status'] = 'answered';
        }

        return $data;
    }

    protected function getRedirectUrl(): ?string
    {
        return static::getResource()::getUrl('index');
    }
}
