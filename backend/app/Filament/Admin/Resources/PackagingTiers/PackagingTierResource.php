<?php

namespace App\Filament\Admin\Resources\PackagingTiers;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\PackagingTiers\Pages\ManagePackagingTiers;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\PackagingTier;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Printing + packaging cost of a print-book parcel, by number of printed books (ShippingCalculator::packagingCost). */
class PackagingTierResource extends Resource
{
    use SuperAdminOnly;

    public const HELP = 'هزینه چاپ و بسته‌بندی بر اساس «تعداد کتاب چاپی» سفارش حساب می‌شود: ردیفی که تعداد در بازه «از … تا …» آن باشد انتخاب و «هزینه» آن برای کل مرسوله گرفته می‌شود. «تا» خالی یعنی «و بیشتر»؛ در این ردیفِ باز، برای هر کتاب بیشتر از «از»، مبلغ «به ازای هر کتاب اضافه» هم اضافه می‌شود. مثال: از ۶ و بیشتر، ۳۰٬۰۰۰ + ۴٬۰۰۰ برای هر کتاب اضافه ← ۸ کتاب = ۳۸٬۰۰۰ تومان.';

    protected static ?string $model = PackagingTier::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = Nav::SHIPPING;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'هزینه چاپ و بسته‌بندی';

    protected static ?string $modelLabel = 'پله هزینه چاپ و بسته‌بندی';

    protected static ?string $pluralModelLabel = 'هزینه چاپ و بسته‌بندی';

    protected static bool $isGloballySearchable = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Callout::make('نحوه محاسبه')->description(self::HELP)->info()->columnSpanFull(),
                TextInput::make('min_qty')
                    ->label('از (تعداد کتاب چاپی)')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->required()
                    ->live(onBlur: true),
                TextInput::make('max_qty')
                    ->label('تا (تعداد کتاب چاپی)')
                    ->numeric()
                    ->integer()
                    ->minValue(fn (Get $get): int => max(1, (int) $get('min_qty')))
                    ->placeholder('و بیشتر')
                    ->helperText('خالی = و بیشتر')
                    ->live(onBlur: true),
                TextInput::make('cost')
                    ->label('هزینه کل مرسوله')
                    ->suffix('تومان')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->required(),
                TextInput::make('per_extra')
                    ->label('به ازای هر کتاب اضافه')
                    ->suffix('تومان')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(0)
                    ->required()
                    ->helperText('فقط در ردیف «و بیشتر»: برای هر کتاب بیشتر از «از».'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('min_qty')
            ->description(self::HELP)
            ->paginated(false)
            ->columns([
                TextColumn::make('range')
                    ->label('تعداد کتاب چاپی')
                    ->state(fn (PackagingTier $record): string => match (true) {
                        $record->max_qty === null => Fa::digits($record->min_qty).' و بیشتر',
                        $record->max_qty === $record->min_qty => Fa::digits($record->min_qty).' کتاب',
                        default => Fa::digits($record->min_qty).' تا '.Fa::digits($record->max_qty).' کتاب',
                    }),
                Columns::toman('cost', 'هزینه'),
                Columns::toman('per_extra', 'به ازای هر کتاب اضافه')
                    ->formatStateUsing(fn ($state): string => $state ? '+ '.Fa::toman($state) : '—'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManagePackagingTiers::route('/'),
        ];
    }
}
