<?php

namespace App\Filament\Admin\Resources\Customers;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\Customers\Pages\ListCustomers;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Admin\Resources\Customers\RelationManagers\DevicesRelationManager;
use App\Filament\Admin\Resources\Customers\RelationManagers\EntitlementsRelationManager;
use App\Filament\Admin\Resources\Customers\RelationManagers\OrdersRelationManager;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Customer;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * App customers = WordPress users of hyperketab.com (wp_user_id). Read-only here; the wallet lives in
 * TeraWallet on the website and is read/changed through WalletGateway (header actions on the view page).
 */
class CustomerResource extends Resource
{
    use SuperAdminOnly;

    protected static ?string $model = Customer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = Nav::SALES;

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'مشتری';

    protected static ?string $pluralModelLabel = 'مشتریان';

    protected static ?string $recordTitleAttribute = 'name';

    public static function getGloballySearchableAttributes(): array
    {
        return ['name', 'phone', 'email'];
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

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('مشخصات')
                    ->icon(Heroicon::OutlinedUser)
                    ->columns(2)
                    ->columnSpan(['lg' => 2])
                    ->schema([
                        TextEntry::make('name')->label('نام')->placeholder('بی‌نام')->weight(FontWeight::SemiBold),
                        TextEntry::make('phone')->label('موبایل')->placeholder('—')->copyable(),
                        TextEntry::make('email')->label('ایمیل')->placeholder('—')->copyable(),
                        TextEntry::make('wp_user_id')
                            ->label('کاربر وردپرس')
                            ->formatStateUsing(fn ($state): string => '#'.$state)
                            ->url(fn (Customer $record): string => rtrim((string) config('hyperketab.wordpress.url'), '/').'/wp-admin/user-edit.php?user_id='.$record->wp_user_id, shouldOpenInNewTab: true)
                            ->helperText('حساب کاربری در سایت'),
                        TextEntry::make('devices_count')
                            ->label('دستگاه‌های فعال / کل')
                            ->state(fn (Customer $record): string => Fa::digits($record->devices()->whereNull('revoked_at')->count()).' / '.Fa::digits($record->devices()->count())),
                        TextEntry::make('orders_count')
                            ->label('سفارش‌ها')
                            ->state(fn (Customer $record): string => Fa::number($record->orders()->count())),
                        Columns::dateTimeEntry('created_at', 'اولین ورود به اپ'),
                        Columns::dateTimeEntry('last_login_at', 'آخرین ورود'),
                    ]),

                Section::make('کیف پول')
                    ->icon(Heroicon::OutlinedWallet)
                    ->description('کیف پول مشترک سایت و اپ (TeraWallet)')
                    ->columnSpan(['lg' => 1])
                    ->schema([
                        TextEntry::make('wallet_balance')
                            ->label('موجودی')
                            ->state(fn (Customer $record): string => CustomerWallet::for($record)->ok
                                ? Fa::toman(CustomerWallet::for($record)->balance)
                                : CustomerWallet::for($record)->error)
                            ->size(fn (Customer $record): TextSize => CustomerWallet::for($record)->ok ? TextSize::Large : TextSize::Small)
                            ->weight(FontWeight::Bold)
                            ->color(fn (Customer $record): string => CustomerWallet::for($record)->ok ? 'primary' : 'danger')
                            ->icon(fn (Customer $record) => CustomerWallet::for($record)->ok ? null : Heroicon::OutlinedExclamationTriangle),
                    ]),

                Section::make('آخرین تراکنش‌های کیف پول')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->columnSpanFull()
                    ->collapsible()
                    ->visible(fn (Customer $record): bool => CustomerWallet::for($record)->ok)
                    ->schema([
                        TextEntry::make('no_transactions')
                            ->hiddenLabel()
                            ->state('تراکنشی ثبت نشده است.')
                            ->color('gray')
                            ->visible(fn (Customer $record): bool => CustomerWallet::for($record)->transactions === []),
                        RepeatableEntry::make('wallet_transactions')
                            ->label('تراکنش‌های کیف پول') // still read by screen readers
                            ->hiddenLabel()
                            ->state(fn (Customer $record): array => CustomerWallet::for($record)->transactions)
                            ->visible(fn (Customer $record): bool => CustomerWallet::for($record)->transactions !== [])
                            ->table([
                                TableColumn::make('نوع'),
                                TableColumn::make('مبلغ'),
                                TableColumn::make('توضیح'),
                                TableColumn::make('تاریخ'),
                            ])
                            ->schema([
                                TextEntry::make('type')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => $state === 'credit' ? 'افزایش' : 'کسر')
                                    ->color(fn (?string $state): string => $state === 'credit' ? 'success' : 'danger'),
                                TextEntry::make('amount')->formatStateUsing(fn ($state): string => Fa::toman($state)),
                                TextEntry::make('note')->placeholder('—'),
                                TextEntry::make('date')->formatStateUsing(fn ($state): string => Fa::dateTime($state)),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('name')->label('نام')->placeholder('بی‌نام')->searchable()->sortable()->weight(FontWeight::SemiBold),
                TextColumn::make('phone')->label('موبایل')->searchable()->placeholder('—'),
                TextColumn::make('email')->label('ایمیل')->searchable()->placeholder('—')->toggleable(),
                TextColumn::make('wp_user_id')->label('کاربر وردپرس')->searchable()->formatStateUsing(fn ($state): string => '#'.$state),
                TextColumn::make('devices_count')
                    ->label('دستگاه‌ها')
                    ->counts(['devices' => fn ($query) => $query->whereNull('revoked_at')])
                    ->formatStateUsing(fn ($state): string => Fa::number($state))
                    ->sortable(),
                TextColumn::make('orders_count')
                    ->label('سفارش‌ها')
                    ->counts('orders')
                    ->formatStateUsing(fn ($state): string => Fa::number($state))
                    ->sortable(),
                Columns::dateTime('last_login_at', 'آخرین ورود'),
                Columns::dateTime('created_at', 'عضویت در اپ')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            OrdersRelationManager::class,
            EntitlementsRelationManager::class,
            DevicesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'view' => ViewCustomer::route('/{record}'),
        ];
    }
}
