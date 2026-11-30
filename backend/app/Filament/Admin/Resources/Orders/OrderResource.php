<?php

namespace App\Filament\Admin\Resources\Orders;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Orders\Pages\EditOrder;
use App\Filament\Admin\Resources\Orders\Pages\ListOrders;
use App\Filament\Admin\Resources\Orders\Pages\ViewOrder;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Book;
use App\Models\Order;
use App\Models\ShippingMethod;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\IconEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** App orders (read-only except status + tracking). Money is toman. */
class OrderResource extends Resource
{
    use SuperAdminOnly;

    public const STATUSES = [
        'pending' => 'در انتظار پرداخت',
        'paid' => 'پرداخت‌شده',
        'processing' => 'در حال آماده‌سازی',
        'shipped' => 'ارسال‌شده',
        'delivered' => 'تحویل‌شده',
        'cancelled' => 'لغوشده',
        'returned' => 'مرجوعی',
        'failed' => 'ناموفق',
    ];

    public const STATUS_COLORS = [
        'pending' => 'gray',
        'paid' => 'info',
        'processing' => 'warning',
        'shipped' => 'primary',
        'delivered' => 'success',
        'cancelled' => 'danger',
        'returned' => 'danger',
        'failed' => 'danger',
    ];

    public const PAY_METHODS = ['wallet' => 'کیف پول', 'gateway' => 'درگاه بانکی'];

    public const STOCK_SHORT = 'کسری موجودی';

    public const ADDRESS_LABELS = [
        'receiver' => 'گیرنده', 'phone' => 'تلفن', 'province' => 'استان', 'city' => 'شهر', 'line' => 'نشانی',
        'plaque' => 'پلاک', 'unit' => 'واحد', 'postal' => 'کد پستی', 'title' => 'عنوان',
    ];

    protected static ?string $model = Order::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShoppingBag;

    protected static string|UnitEnum|null $navigationGroup = Nav::SALES;

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'سفارش';

    protected static ?string $pluralModelLabel = 'سفارش‌ها';

    protected static ?string $recordTitleAttribute = 'number';

    public static function getNavigationBadge(): ?string
    {
        $count = Order::query()->whereIn('status', ['paid', 'processing'])->count();

        return $count ? Fa::digits($count) : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'سفارش‌های پرداخت‌شده یا در حال آماده‌سازی';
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

    /** only the status and the parcel tracking code are editable */
    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('وضعیت سفارش')
                    ->columns(2)
                    ->schema([
                        Select::make('status')
                            ->label('وضعیت')
                            ->options(self::STATUSES)
                            ->required()
                            ->native(false),
                        TextInput::make('tracking')
                            ->label('کد رهگیری مرسوله')
                            ->maxLength(40)
                            ->helperText('برای سفارش‌های چاپی پس از تحویل به پست/پیک.'),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('سفارش')
                    ->icon(Heroicon::OutlinedShoppingBag)
                    ->columns(3)
                    ->columnSpan(['lg' => 2])
                    ->schema([
                        TextEntry::make('number')->label('شماره سفارش')->copyable()->weight(FontWeight::Bold),
                        TextEntry::make('status')
                            ->label('وضعیت')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                            ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
                        TextEntry::make('pay_method')
                            ->label('روش پرداخت')
                            ->badge()
                            ->formatStateUsing(fn (string $state): string => self::PAY_METHODS[$state] ?? $state),
                        TextEntry::make('customer.name')
                            ->label('مشتری')
                            ->placeholder('بی‌نام')
                            ->url(fn (Order $record): ?string => $record->customer ? CustomerResource::getUrl('view', ['record' => $record->customer]) : null),
                        TextEntry::make('customer.phone')->label('موبایل')->placeholder('—'),
                        TextEntry::make('wc_order_id')->label('سفارش ووکامرس')->placeholder('ثبت نشده'),
                        Columns::dateTimeEntry('created_at', 'ثبت'),
                        Columns::dateTimeEntry('paid_at', 'پرداخت'),
                        TextEntry::make('coupon')->label('کد تخفیف')->placeholder('—'),
                        TextEntry::make('stock_short')
                            ->label('موجودی')
                            ->state(fn (Order $record): string => self::STOCK_SHORT.' — موجودی نسخه چاپی هنگام پرداخت کافی نبود.')
                            ->badge()
                            ->color('danger')
                            ->visible(fn (Order $record): bool => (bool) $record->stock_short),
                    ]),

                Section::make('مبالغ')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->columnSpan(['lg' => 1])
                    ->inlineLabel()
                    ->schema([
                        Columns::tomanEntry('subtotal', 'جمع اقلام'),
                        Columns::tomanEntry('discount', 'تخفیف'),
                        Columns::tomanEntry('coupon_off', 'تخفیف کد'),
                        Columns::tomanEntry('packaging', 'چاپ و بسته‌بندی'),
                        Columns::tomanEntry('shipping', 'هزینه ارسال'),
                        IconEntry::make('free_shipping')->label('ارسال رایگان')->boolean(),
                        Columns::tomanEntry('total', 'مبلغ نهایی')->weight(FontWeight::Bold)->size(TextSize::Large)->color('primary'),
                    ]),

                Section::make('اقلام سفارش')
                    ->icon(Heroicon::OutlinedBookOpen)
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->state(fn (Order $record): array => self::itemsForDisplay($record))
                            ->table([
                                TableColumn::make('کتاب'),
                                TableColumn::make('نسخه'),
                                TableColumn::make('تعداد'),
                                TableColumn::make('قیمت واحد'),
                                TableColumn::make('جمع'),
                            ])
                            ->schema([
                                TextEntry::make('title'),
                                TextEntry::make('format')
                                    ->badge()
                                    ->formatStateUsing(fn (?string $state): string => Fa::format($state))
                                    ->color(fn (?string $state): string => Fa::FORMAT_COLORS[$state] ?? 'gray'),
                                TextEntry::make('qty')->formatStateUsing(fn ($state): string => Fa::number($state)),
                                TextEntry::make('price')->formatStateUsing(fn ($state): string => Fa::toman($state)),
                                TextEntry::make('line_total')->formatStateUsing(fn ($state): string => Fa::toman($state))->weight(FontWeight::SemiBold),
                            ]),
                    ]),

                Section::make('ارسال')
                    ->icon(Heroicon::OutlinedTruck)
                    ->columnSpanFull()
                    ->columns(3)
                    ->visible(fn (Order $record): bool => filled($record->ship_method) || filled($record->address))
                    ->schema([
                        TextEntry::make('ship_method')
                            ->label('روش ارسال')
                            ->formatStateUsing(fn (?string $state): string => ShippingMethod::where('key', $state)->value('title') ?? (string) $state)
                            ->placeholder('—'),
                        TextEntry::make('tracking')->label('کد رهگیری')->placeholder('ثبت نشده')->copyable(),
                        TextEntry::make('address_text')
                            ->label('نشانی')
                            ->state(fn (Order $record): ?string => self::addressText($record->address))
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customer'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('number')
                    ->label('شماره')
                    ->weight(FontWeight::SemiBold)
                    ->searchable()
                    ->copyable(),
                TextColumn::make('customer.name')
                    ->label('مشتری')
                    ->description(fn (Order $record): ?string => $record->customer?->phone)
                    ->placeholder('بی‌نام')
                    ->searchable(['name', 'phone']),
                TextColumn::make('items_count')
                    ->label('اقلام')
                    ->state(fn (Order $record): string => Fa::digits(collect($record->items)->sum(fn ($i) => (int) ($i['qty'] ?? 1))).' کتاب')
                    ->description(fn (Order $record): string => collect($record->items)->pluck('format')->unique()->map(fn ($f) => Fa::format($f))->implode('، ')),
                Columns::toman('total', 'مبلغ'),
                TextColumn::make('pay_method')
                    ->label('پرداخت')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (string $state): string => self::PAY_METHODS[$state] ?? $state),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray')
                    ->sortable(),
                // paid while the print stock had run out (OrderService::markPaid): needs the admin's attention
                TextColumn::make('stock_short')
                    ->label('موجودی')
                    ->state(fn (Order $record): ?string => $record->stock_short ? self::STOCK_SHORT : null)
                    ->badge()
                    ->color('danger')
                    ->icon(Heroicon::ExclamationTriangle)
                    ->tooltip('سفارش پرداخت شده، ولی موجودی نسخه چاپی کافی نبود.')
                    ->placeholder(''),
                IconColumn::make('free_shipping')->label('ارسال رایگان')->boolean()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('tracking')->label('کد رهگیری')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Columns::dateTime('created_at', 'ثبت'),
                Columns::dateTime('paid_at', 'پرداخت')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options(self::STATUSES)->multiple(),
                SelectFilter::make('pay_method')->label('روش پرداخت')->options(self::PAY_METHODS),
                Filter::make('stock_short')
                    ->label('فقط سفارش‌هایی که موجودی چاپی نداشتند')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $query->where('stock_short', true)),
                Filter::make('print')
                    ->label('فقط سفارش‌های چاپی (نیازمند ارسال)')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => self::scopePrint($query)),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make()->label('وضعیت'),
            ]);
    }

    /** orders that include printed books (they carry a shipping method / address) */
    public static function scopePrint(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->whereNotNull('ship_method')->orWhereNotNull('address'));
    }

    /** @return list<array{title:string, format:?string, qty:int, price:int, line_total:int}> */
    public static function itemsForDisplay(Order $order): array
    {
        $items = collect($order->items ?? []);
        $titles = Book::query()->whereIn('id', $items->pluck('book_id')->filter()->unique())->pluck('title', 'id');

        return $items->map(fn (array $item): array => [
            'title' => $item['title'] ?? $titles[$item['book_id'] ?? 0] ?? ('کتاب #'.($item['book_id'] ?? '?')),
            'format' => $item['format'] ?? null,
            'qty' => (int) ($item['qty'] ?? 1),
            'price' => (int) ($item['price'] ?? 0),
            'line_total' => (int) ($item['qty'] ?? 1) * (int) ($item['price'] ?? 0),
        ])->values()->all();
    }

    public static function addressText(?array $address): ?string
    {
        if (blank($address)) {
            return null;
        }
        $a = fn (string $k): ?string => filled($address[$k] ?? null) ? (string) $address[$k] : null;
        $line = implode('، ', array_filter([
            $a('province'), $a('city'), $a('line'),
            $a('plaque') ? 'پلاک '.$a('plaque') : null,
            $a('unit') ? 'واحد '.$a('unit') : null,
            $a('postal') ? 'کد پستی '.$a('postal') : null,
        ]));
        $who = implode(' · ', array_filter([$a('receiver'), $a('phone')]));

        if ($line === '' && $who === '') {
            // unknown shape — show key: value pairs
            return collect($address)->map(fn ($v, $k) => (self::ADDRESS_LABELS[$k] ?? $k).': '.(is_scalar($v) ? $v : json_encode($v, JSON_UNESCAPED_UNICODE)))->implode('، ');
        }

        return trim($line.($who !== '' ? ' — '.$who : ''));
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'view' => ViewOrder::route('/{record}'),
            'edit' => EditOrder::route('/{record}/edit'),
        ];
    }
}
