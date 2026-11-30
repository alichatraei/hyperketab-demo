<?php

namespace App\Filament\Shared\Resources\Categories;

use App\Filament\Shared\Resources\Books\Schemas\BookForm;
use App\Filament\Shared\Resources\Categories\Pages\ManageCategories;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Category;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Book categories — shared by both panels. icon_key picks the category illustration in the app. */
class CategoryResource extends Resource
{
    public const ICONS = [
        'novel' => 'رمان و داستان',
        'psy' => 'روان‌شناسی',
        'kids' => 'کودک و نوجوان',
        'history' => 'تاریخ',
        'poetry' => 'شعر',
        'business' => 'کسب‌وکار',
        'philo' => 'فلسفه',
        'science' => 'علمی',
    ];

    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSwatch;

    protected static string|UnitEnum|null $navigationGroup = Nav::CATALOG;

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'دسته‌بندی';

    protected static ?string $pluralModelLabel = 'دسته‌بندی‌ها';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')
                    ->label('نام')
                    ->required()
                    ->maxLength(255)
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state, string $operation): void {
                        if ($operation === 'create' && (blank($get('slug')) || $get('slug') === BookForm::slug($old))) {
                            $set('slug', BookForm::slug($state));
                        }
                    }),
                TextInput::make('slug')
                    ->label('نامک (slug)')
                    ->required()
                    ->maxLength(255)
                    ->unique()
                    ->rule('regex:/^[\pL\pN\-]+$/u'),
                Select::make('icon_key')
                    ->label('تصویر دسته در اپ')
                    ->options(self::ICONS)
                    ->native(false),
                TextInput::make('sort')
                    ->label('ترتیب نمایش')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->default(0)
                    ->required(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort')
            ->reorderable('sort')
            ->columns([
                TextColumn::make('sort')->label('#')->formatStateUsing(fn ($state): string => Fa::digits($state))->sortable(),
                TextColumn::make('name')->label('نام')->searchable()->sortable(),
                TextColumn::make('slug')->label('نامک')->searchable()->toggleable(),
                TextColumn::make('icon_key')
                    ->label('تصویر')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => self::ICONS[$state] ?? (string) $state)
                    ->placeholder('—'),
                TextColumn::make('books_count')
                    ->label('تعداد کتاب')
                    ->counts('books')
                    ->formatStateUsing(fn ($state): string => Fa::number($state))
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCategories::route('/'),
        ];
    }
}
