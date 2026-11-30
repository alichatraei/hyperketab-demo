<?php

namespace App\Filament\Admin\Resources\ShippingOffers;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\ShippingOffers\Pages\ManageShippingOffers;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\ShippingOffer;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

/**
 * «پیشنهاد ارسال رایگان»: when any live offer is met, packaging AND shipping are zero
 * (ShippingCalculator::offerStatus / quote); otherwise the app shows how much is missing.
 */
class ShippingOfferResource extends Resource
{
    use SuperAdminOnly;

    public const TYPES = [
        'amount' => 'خرید بیش از X تومان کتاب چاپی',
        'count' => 'خرید Y عدد کتاب چاپی',
    ];

    public const HELP = 'وقتی سبد خرید شرط یکی از پیشنهادهای فعال را داشته باشد، هزینه «چاپ و بسته‌بندی» و «ارسال» هر دو صفر می‌شوند. اگر هنوز نرسیده باشد، اپ مقدار باقی‌مانده را نشان می‌دهد و با بنر «بازگشت و خرید بیشتر» مشتری را به ادامه خرید دعوت می‌کند. فقط مبلغ و تعداد کتاب‌های چاپی حساب می‌شود.';

    protected static ?string $model = ShippingOffer::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGift;

    protected static string|UnitEnum|null $navigationGroup = Nav::SHIPPING;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'پیشنهاد ارسال رایگان';

    protected static ?string $modelLabel = 'پیشنهاد ارسال رایگان';

    protected static ?string $pluralModelLabel = 'پیشنهادهای ارسال رایگان';

    protected static bool $isGloballySearchable = false;

    public static function describe(ShippingOffer $offer): string
    {
        return $offer->type === 'amount'
            ? 'خرید بیش از '.Fa::toman($offer->threshold).' کتاب چاپی'
            : 'خرید '.Fa::digits($offer->threshold).' عدد کتاب چاپی';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Callout::make('ارسال رایگان چطور کار می‌کند؟')->description(self::HELP)->info()->columnSpanFull(),
                Select::make('type')
                    ->label('نوع شرط')
                    ->options(self::TYPES)
                    ->default('amount')
                    ->required()
                    ->native(false)
                    ->live(),
                TextInput::make('threshold')
                    ->label(fn (Get $get): string => $get('type') === 'count' ? 'حداقل تعداد کتاب چاپی (Y)' : 'حداقل مبلغ کتاب چاپی (X)')
                    ->suffix(fn (Get $get): string => $get('type') === 'count' ? 'کتاب' : 'تومان')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->required(),
                Toggle::make('is_active')->label('فعال')->default(true)->inline(false)->columnSpanFull(),
                DateTimePicker::make('starts_at')
                    ->label('شروع')
                    ->seconds(false)
                    ->timezone(Fa::TIMEZONE)
                    ->helperText('خالی = از همین حالا'),
                DateTimePicker::make('ends_at')
                    ->label('پایان')
                    ->seconds(false)
                    ->timezone(Fa::TIMEZONE)
                    ->after('starts_at')
                    ->helperText('خالی = بدون تاریخ پایان'),
                TextInput::make('note')
                    ->label('توضیح تکمیلی')
                    ->maxLength(255)
                    ->placeholder('مثلاً «فقط تا پایان آذر»')
                    ->helperText('زیر پیام پیشنهاد در سبد خرید نمایش داده می‌شود.')
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->description(self::HELP)
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('condition')
                    ->label('شرط')
                    ->state(fn (ShippingOffer $record): string => self::describe($record))
                    ->description(fn (ShippingOffer $record): ?string => $record->note),
                TextColumn::make('window')
                    ->label('بازه زمانی')
                    ->state(fn (ShippingOffer $record): string => match (true) {
                        ! $record->starts_at && ! $record->ends_at => 'همیشه',
                        default => ($record->starts_at ? 'از '.Fa::dateTime($record->starts_at) : 'از حالا')
                            .' '.($record->ends_at ? 'تا '.Fa::dateTime($record->ends_at) : 'بدون پایان'),
                    }),
                TextColumn::make('live')
                    ->label('وضعیت اکنون')
                    ->badge()
                    ->state(fn (ShippingOffer $record): string => self::isLive($record) ? 'در حال اجرا' : 'غیرفعال')
                    ->color(fn (ShippingOffer $record): string => self::isLive($record) ? 'success' : 'gray'),
                ToggleColumn::make('is_active')->label('فعال'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /** same rule as ShippingOffer::scopeLive(), without a query per row */
    public static function isLive(ShippingOffer $offer): bool
    {
        $now = now();

        return $offer->is_active
            && (! $offer->starts_at || $offer->starts_at->lte($now))
            && (! $offer->ends_at || $offer->ends_at->gte($now));
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageShippingOffers::route('/'),
        ];
    }
}
