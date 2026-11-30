<?php

namespace App\Filament\Admin\Resources\ShippingMethods;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\ShippingMethods\Pages\ManageShippingMethods;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\ShippingMethod;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Post / courier… for print books: cost + per book after the first, optionally limited to some cities. */
class ShippingMethodResource extends Resource
{
    use SuperAdminOnly;

    protected static ?string $model = ShippingMethod::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = Nav::SHIPPING;

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'روش ارسال';

    protected static ?string $pluralModelLabel = 'روش‌های ارسال';

    protected static ?string $recordTitleAttribute = 'title';

    protected static bool $isGloballySearchable = false;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('title')->label('عنوان')->required()->maxLength(255)->placeholder('پست پیشتاز'),
                TextInput::make('key')
                    ->label('کلید')
                    ->required()
                    ->maxLength(32)
                    ->unique()
                    ->alphaDash()
                    ->placeholder('post')
                    ->helperText('شناسه لاتین که اپ و سفارش‌ها با آن کار می‌کنند؛ پس از استفاده تغییر ندهید.'),
                TextInput::make('eta')->label('زمان تحویل')->maxLength(255)->placeholder('۲ تا ۴ روز کاری')->columnSpanFull(),
                TextInput::make('cost')
                    ->label('هزینه ارسال')
                    ->suffix('تومان')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->required()
                    ->helperText('برای اولین کتاب چاپی.'),
                TextInput::make('per_extra')
                    ->label('به ازای هر کتاب بعد از اولی')
                    ->suffix('تومان')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(0)
                    ->required(),
                TagsInput::make('cities')
                    ->label('فقط برای این شهرها')
                    ->placeholder('نام شهر + Enter')
                    ->helperText('خالی = همه شهرها. نام شهر باید دقیقاً مثل نشانی مشتری باشد (مثلاً «تهران»).')
                    ->columnSpanFull(),
                Toggle::make('is_active')->label('فعال')->default(true)->inline(false),
                TextInput::make('sort')->label('ترتیب نمایش')->numeric()->integer()->minValue(0)->default(0)->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->reorderable('sort')
            ->paginated(false)
            ->columns([
                TextColumn::make('title')->label('عنوان')->description(fn (ShippingMethod $record): ?string => $record->eta),
                TextColumn::make('key')->label('کلید')->badge()->color('gray'),
                Columns::toman('cost', 'هزینه'),
                Columns::toman('per_extra', 'هر کتاب بعد از اولی')
                    ->formatStateUsing(fn ($state): string => $state ? '+ '.Fa::toman($state) : '—'),
                TextColumn::make('cities')
                    ->label('شهرها')
                    ->badge()
                    ->placeholder('همه شهرها'),
                ToggleColumn::make('is_active')->label('فعال'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageShippingMethods::route('/'),
        ];
    }
}
