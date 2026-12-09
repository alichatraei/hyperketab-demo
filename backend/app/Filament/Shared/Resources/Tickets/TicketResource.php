<?php

namespace App\Filament\Shared\Resources\Tickets;

use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Shared\Resources\Books\BookResource;
use App\Filament\Shared\Resources\Tickets\Pages\ListTickets;
use App\Filament\Shared\Resources\Tickets\Pages\ViewTicket;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Ticket;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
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

/**
 * «تیکت‌های پشتیبانی» in both panels: conversations with app customers. The list opens on the tickets waiting for an
 * answer; the ticket page shows the thread with its files and lets staff reply (the customer gets a push and sees it
 * in the app), change the status, priority or category, and assign it to a panel user.
 * Links to the customer's and order's pages are only shown in /admin (those resources live there).
 */
class TicketResource extends Resource
{
    protected static ?string $model = Ticket::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static string|UnitEnum|null $navigationGroup = Nav::SUPPORT;

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'تیکت';

    protected static ?string $pluralModelLabel = 'تیکت‌های پشتیبانی';

    protected static ?string $navigationLabel = 'تیکت‌ها';

    protected static ?string $recordTitleAttribute = 'subject';

    public static function getNavigationBadge(): ?string
    {
        $open = Ticket::query()->needsReply()->count();

        return $open ? Fa::digits($open) : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'در انتظار پاسخ';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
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

    /** the customer / order pages exist in «مدیریت کل» only */
    public static function inAdminPanel(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin';
    }

    /** @return array<int, string> active panel users, for «ارجاع» */
    public static function staffOptions(): array
    {
        return User::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('گفتگو')
                    ->icon(Heroicon::OutlinedChatBubbleLeftRight)
                    ->columnSpan(['lg' => 2])
                    ->schema([
                        ViewEntry::make('thread')->hiddenLabel()->view('filament.tickets.thread'),
                    ]),
                Section::make('جزئیات')
                    ->icon(Heroicon::OutlinedInformationCircle)
                    ->columnSpan(['lg' => 1])
                    ->schema([
                        TextEntry::make('status')->label('وضعیت')->badge()
                            ->formatStateUsing(fn (string $state): string => Ticket::statusLabel($state))
                            ->color(fn (string $state): string => Ticket::STATUS_COLORS[$state] ?? 'gray'),
                        TextEntry::make('category')->label('دسته')->formatStateUsing(fn (?string $state): string => Ticket::categoryLabel($state)),
                        TextEntry::make('priority')->label('اولویت')->badge()
                            ->formatStateUsing(fn (?string $state): string => Ticket::priorityLabel($state))
                            ->color(fn (?string $state): string => Ticket::PRIORITY_COLORS[$state] ?? 'gray'),
                        TextEntry::make('assignee.name')->label('مسئول')->placeholder('ارجاع نشده'),
                        TextEntry::make('customer.name')
                            ->label('مشتری')
                            ->placeholder('بی‌نام')
                            ->url(fn (Ticket $record): ?string => $record->customer && self::inAdminPanel() ? CustomerResource::getUrl('view', ['record' => $record->customer]) : null),
                        TextEntry::make('customer.phone')->label('موبایل')->placeholder('—')
                            ->formatStateUsing(fn (?string $state): string => Fa::digits($state)),
                        TextEntry::make('customer.email')->label('ایمیل')->placeholder('—')->visible(fn (Ticket $record): bool => filled($record->customer?->email)),
                        TextEntry::make('order.number')
                            ->label('سفارش')
                            ->visible(fn (Ticket $record): bool => $record->order_id !== null)
                            ->url(fn (Ticket $record): ?string => $record->order && self::inAdminPanel() ? OrderResource::getUrl('view', ['record' => $record->order]) : null),
                        TextEntry::make('book.title')
                            ->label('کتاب')
                            ->visible(fn (Ticket $record): bool => $record->book_id !== null)
                            ->url(fn (Ticket $record): ?string => $record->book ? BookResource::getUrl('edit', ['record' => $record->book]) : null),
                        Columns::dateTimeEntry('created_at', 'ثبت'),
                        Columns::dateTimeEntry('last_message_at', 'آخرین پیام'),
                        Columns::dateTimeEntry('closed_at', 'بسته شد')->visible(fn (Ticket $record): bool => $record->isClosed()),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', 'assignee', 'latestMessage']))
            ->defaultSort('last_message_at', 'desc')
            ->description('گفتگوهای مشتری‌ها از بخش «تیکت‌های پشتیبانی» اپ اندروید و وب‌اپ. پاسخ شما با اعلان به اپ مشتری می‌رسد.')
            ->columns([
                TextColumn::make('id')->label('#')->formatStateUsing(fn ($state): string => Fa::digits($state))->sortable(),
                TextColumn::make('subject')
                    ->label('موضوع')
                    ->searchable()
                    ->weight(fn (Ticket $record): FontWeight => $record->status === 'open' ? FontWeight::Bold : FontWeight::Medium)
                    ->description(fn (Ticket $record): string => Ticket::categoryLabel($record->category).' · '.($record->latestMessage ? ($record->latestMessage->isStaff() ? 'پشتیبانی: ' : '').$record->latestMessage->excerpt(70) : ''))
                    ->wrap()
                    // keeps the subject and its excerpt readable when the panel is narrow (the table scrolls instead)
                    ->extraHeaderAttributes(['style' => 'min-width: 15rem']),
                TextColumn::make('customer.name')
                    ->label('مشتری')
                    ->placeholder('بی‌نام')
                    ->description(fn (Ticket $record): ?string => $record->customer?->phone ? Fa::digits($record->customer->phone) : null)
                    ->searchable(['name', 'phone']),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Ticket::statusLabel($state))
                    ->color(fn (string $state): string => Ticket::STATUS_COLORS[$state] ?? 'gray')
                    ->sortable(),
                TextColumn::make('priority')
                    ->label('اولویت')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => Ticket::priorityLabel($state))
                    ->color(fn (?string $state): string => Ticket::PRIORITY_COLORS[$state] ?? 'gray')
                    ->sortable()
                    ->toggleable()
                    ->visibleFrom('xl'),
                TextColumn::make('assignee.name')->label('مسئول')->placeholder('—')->toggleable()->visibleFrom('xl'),
                Columns::dateTime('last_message_at', 'آخرین پیام'),
                Columns::dateTime('created_at', 'ثبت')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options(Ticket::STATUSES)->multiple(),
                SelectFilter::make('category')->label('دسته')->options(Ticket::CATEGORIES),
                SelectFilter::make('priority')->label('اولویت')->options(Ticket::PRIORITIES),
                SelectFilter::make('assigned_to')->label('مسئول')->options(fn (): array => self::staffOptions()),
            ])
            ->recordActions([
                ViewAction::make()->label('مشاهده و پاسخ'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
            'view' => ViewTicket::route('/{record}'),
        ];
    }
}
