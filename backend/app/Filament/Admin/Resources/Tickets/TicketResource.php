<?php

namespace App\Filament\Admin\Resources\Tickets;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Tickets\Pages\EditTicket;
use App\Filament\Admin\Resources\Tickets\Pages\ListTickets;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Ticket;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Support tickets sent from the app. The admin writes the answer and sets the status. */
class TicketResource extends Resource
{
    use SuperAdminOnly;

    public const STATUSES = ['open' => 'باز', 'answered' => 'پاسخ داده شد', 'closed' => 'بسته'];

    public const STATUS_COLORS = ['open' => 'warning', 'answered' => 'success', 'closed' => 'gray'];

    protected static ?string $model = Ticket::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|UnitEnum|null $navigationGroup = Nav::SUPPORT;

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'تیکت';

    protected static ?string $pluralModelLabel = 'تیکت‌ها';

    protected static ?string $recordTitleAttribute = 'subject';

    public static function getNavigationBadge(): ?string
    {
        $open = Ticket::query()->where('status', 'open')->count();

        return $open ? Fa::digits($open) : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('پیام مشتری')
                    ->icon(Heroicon::OutlinedChatBubbleLeftEllipsis)
                    ->columns(2)
                    ->schema([
                        TextEntry::make('customer.name')
                            ->label('مشتری')
                            ->placeholder('بی‌نام')
                            ->url(fn (?Ticket $record): ?string => $record?->customer ? CustomerResource::getUrl('view', ['record' => $record->customer]) : null),
                        TextEntry::make('customer.phone')->label('موبایل')->placeholder('—'),
                        TextEntry::make('subject')->label('موضوع')->columnSpanFull(),
                        TextEntry::make('body')->label('متن')->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-wrap']),
                        Columns::dateTimeEntry('created_at', 'ارسال'),
                        Columns::dateTimeEntry('updated_at', 'آخرین تغییر'),
                    ]),
                Section::make('پاسخ')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->schema([
                        Textarea::make('answer')
                            ->label('متن پاسخ')
                            ->rows(6)
                            ->helperText('در اپ برای مشتری نمایش داده می‌شود. با ذخیره پاسخ، وضعیت «باز» به «پاسخ داده شد» تغییر می‌کند.'),
                        Select::make('status')
                            ->label('وضعیت')
                            ->options(self::STATUSES)
                            ->required()
                            ->native(false),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customer'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('subject')
                    ->label('موضوع')
                    ->searchable()
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Ticket $record): string => str($record->body)->limit(80)->toString()),
                TextColumn::make('customer.name')
                    ->label('مشتری')
                    ->placeholder('بی‌نام')
                    ->description(fn (Ticket $record): ?string => $record->customer?->phone)
                    ->searchable(['name', 'phone']),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray')
                    ->sortable(),
                Columns::dateTime('created_at', 'ارسال'),
                Columns::dateTime('updated_at', 'آخرین تغییر')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options(self::STATUSES),
            ])
            ->recordActions([
                EditAction::make()->label('پاسخ'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
            'edit' => EditTicket::route('/{record}/edit'),
        ];
    }
}
