<?php

namespace App\Filament\Shared\Resources\Tickets\Pages;

use App\Filament\Shared\Resources\Tickets\TicketResource;
use App\Filament\Support\Fa;
use App\Models\Ticket;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/** Opens on «در انتظار پاسخ»: the tickets whose customer wrote last. */
class ListTickets extends ListRecords
{
    protected static string $resource = TicketResource::class;

    public function getTabs(): array
    {
        $open = Ticket::query()->needsReply()->count();
        $mine = Ticket::query()->where('assigned_to', auth()->id())->where('status', '!=', 'closed')->count();

        return [
            'open' => Tab::make('در انتظار پاسخ')
                ->modifyQueryUsing(fn (Builder $query) => $query->needsReply())
                ->badge($open ? Fa::digits($open) : null)
                ->badgeColor('warning'),
            'mine' => Tab::make('ارجاع به من')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('assigned_to', auth()->id())->where('status', '!=', 'closed'))
                ->badge($mine ? Fa::digits($mine) : null),
            'answered' => Tab::make('پاسخ داده شده')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', ['answered', 'waiting'])),
            'closed' => Tab::make('بسته')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('status', 'closed')),
            'all' => Tab::make('همه'),
        ];
    }
}
