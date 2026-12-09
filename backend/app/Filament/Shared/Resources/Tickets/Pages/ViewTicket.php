<?php

namespace App\Filament\Shared\Resources\Tickets\Pages;

use App\Filament\Shared\Resources\Tickets\TicketActions;
use App\Filament\Shared\Resources\Tickets\TicketResource;
use App\Filament\Support\Fa;
use App\Models\Ticket;
use App\Services\Tickets\TicketService;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;

/** The thread with its files, the ticket's details, and the staff actions. Opening it marks the customer's messages seen. */
class ViewTicket extends ViewRecord
{
    protected static string $resource = TicketResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        app(TicketService::class)->markSeenByStaff($this->getRecord());
    }

    public function getTitle(): string|Htmlable
    {
        /** @var Ticket $ticket */
        $ticket = $this->getRecord();

        return 'تیکت '.Fa::digits('#'.$ticket->id).' · '.$ticket->subject;
    }

    protected function getHeaderActions(): array
    {
        return [
            TicketActions::reply(),
            TicketActions::details(),
            TicketActions::assign(),
            TicketActions::close(),
            TicketActions::reopen(),
        ];
    }
}
