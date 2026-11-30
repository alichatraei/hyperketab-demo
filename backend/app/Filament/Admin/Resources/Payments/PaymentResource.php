<?php

namespace App\Filament\Admin\Resources\Payments;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Orders\OrderResource;
use App\Filament\Admin\Resources\Payments\Pages\ListPayments;
use App\Filament\Admin\Resources\Payments\Pages\ViewPayment;
use App\Filament\Support\Columns;
use App\Filament\Support\Nav;
use App\Models\Payment;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Gateway payments (order payments and wallet top-ups). Read-only. */
class PaymentResource extends Resource
{
    use SuperAdminOnly;

    public const KINDS = ['order' => 'پرداخت سفارش', 'topup' => 'شارژ کیف پول'];

    public const STATUSES = ['pending' => 'در انتظار', 'paid' => 'موفق', 'failed' => 'ناموفق'];

    public const STATUS_COLORS = ['pending' => 'gray', 'paid' => 'success', 'failed' => 'danger'];

    protected static ?string $model = Payment::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static string|UnitEnum|null $navigationGroup = Nav::SALES;

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'پرداخت';

    protected static ?string $pluralModelLabel = 'پرداخت‌ها';

    protected static ?string $recordTitleAttribute = 'track_id';

    protected static bool $isGloballySearchable = false;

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

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('پرداخت')
                    ->icon(Heroicon::OutlinedCreditCard)
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('kind')->label('نوع')->badge()->formatStateUsing(fn (string $state): string => self::KINDS[$state] ?? $state),
                        TextEntry::make('status')
                            ->label('وضعیت')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                            ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
                        Columns::tomanEntry('amount', 'مبلغ')->weight(FontWeight::Bold),
                        TextEntry::make('customer.name')
                            ->label('مشتری')
                            ->placeholder('بی‌نام')
                            ->url(fn (Payment $record): ?string => $record->customer ? CustomerResource::getUrl('view', ['record' => $record->customer]) : null),
                        TextEntry::make('order.number')
                            ->label('سفارش')
                            ->placeholder('—')
                            ->url(fn (Payment $record): ?string => $record->order ? OrderResource::getUrl('view', ['record' => $record->order]) : null),
                        TextEntry::make('gateway')->label('درگاه'),
                        TextEntry::make('track_id')->label('شناسه پیگیری درگاه (trackId)')->placeholder('—')->copyable(),
                        TextEntry::make('ref_number')->label('شماره مرجع بانک')->placeholder('—')->copyable(),
                        TextEntry::make('card')->label('کارت')->placeholder('—'),
                        // top-ups: credited to TeraWallet after the payment is verified (hk:reconcile-payments retries)
                        Columns::dateTimeEntry('credited_at', 'واریز به کیف پول')
                            ->placeholder('هنوز واریز نشده')
                            ->visible(fn (Payment $record): bool => $record->kind === 'topup' && $record->status === 'paid'),
                        TextEntry::make('wallet_txn')->label('تراکنش کیف پول')->placeholder('—')->visible(fn (Payment $record): bool => filled($record->wallet_txn)),
                        Columns::dateTimeEntry('created_at', 'ایجاد'),
                        Columns::dateTimeEntry('verified_at', 'تأیید'),
                    ]),
                Section::make('پاسخ درگاه')
                    ->icon(Heroicon::OutlinedCodeBracket)
                    ->collapsed()
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('payload')
                            ->hiddenLabel()
                            ->state(fn (Payment $record): string => $record->payload ? json_encode($record->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '—')
                            ->fontFamily(FontFamily::Mono)
                            ->extraAttributes(['dir' => 'ltr', 'style' => 'white-space: pre-wrap']),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer', 'order']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('kind')->label('نوع')->badge()->color('gray')->formatStateUsing(fn (string $state): string => self::KINDS[$state] ?? $state),
                TextColumn::make('customer.name')
                    ->label('مشتری')
                    ->placeholder('بی‌نام')
                    ->description(fn (Payment $record): ?string => $record->customer?->phone)
                    ->searchable(['name', 'phone']),
                TextColumn::make('order.number')->label('سفارش')->placeholder('—')->searchable(),
                Columns::toman('amount', 'مبلغ'),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
                TextColumn::make('track_id')->label('trackId')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('ref_number')->label('مرجع بانک')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('gateway')->label('درگاه')->toggleable(isToggledHiddenByDefault: true),
                Columns::dateTime('created_at', 'تاریخ'),
            ])
            ->filters([
                SelectFilter::make('kind')->label('نوع')->options(self::KINDS),
                SelectFilter::make('status')->label('وضعیت')->options(self::STATUSES),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPayments::route('/'),
            'view' => ViewPayment::route('/{record}'),
        ];
    }
}
