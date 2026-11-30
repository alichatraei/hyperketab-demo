<?php

namespace App\Filament\Admin\Resources\Users;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\Users\Pages\ManageUsers;
use App\Filament\Support\Columns;
use App\Filament\Support\Nav;
use App\Models\User;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Panel administrators (not app customers). super → both panels, content → «مدیریت محتوا» only. */
class UserResource extends Resource
{
    use SuperAdminOnly;

    public const ROLES = ['super' => 'مدیر کل', 'content' => 'مدیر محتوا'];

    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = Nav::SYSTEM;

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'مدیر پنل';

    protected static ?string $pluralModelLabel = 'مدیران پنل';

    protected static ?string $recordTitleAttribute = 'name';

    protected static bool $isGloballySearchable = false;

    public static function canDelete(Model $record): bool
    {
        return $record->isNot(auth()->user());
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('name')->label('نام')->required()->maxLength(255),
                TextInput::make('email')->label('ایمیل')->email()->required()->maxLength(255)->unique(),
                TextInput::make('password')
                    ->label(fn (string $operation): string => $operation === 'create' ? 'رمز عبور' : 'رمز عبور جدید')
                    ->password()
                    ->revealable()
                    ->minLength(8)
                    ->maxLength(255)
                    ->required(fn (string $operation): bool => $operation === 'create')
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->helperText(fn (string $operation): ?string => $operation === 'edit' ? 'خالی بگذارید تا تغییر نکند.' : 'حداقل ۸ کاراکتر.'),
                Select::make('role')
                    ->label('نقش')
                    ->options(self::ROLES)
                    ->default('content')
                    ->required()
                    ->native(false)
                    // an admin cannot demote themself (and lock everyone out)
                    ->disabled(fn (?User $record): bool => $record?->is(auth()->user()) ?? false)
                    ->helperText('مدیر کل: هر دو پنل · مدیر محتوا: فقط کتاب‌ها و دسته‌بندی‌ها'),
                Toggle::make('is_active')
                    ->label('فعال')
                    ->default(true)
                    ->inline(false)
                    ->disabled(fn (?User $record): bool => $record?->is(auth()->user()) ?? false),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at')
            ->columns([
                TextColumn::make('name')->label('نام')->searchable()->sortable(),
                TextColumn::make('email')->label('ایمیل')->searchable(),
                TextColumn::make('role')
                    ->label('نقش')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::ROLES[$state] ?? $state)
                    ->color(fn (string $state): string => $state === 'super' ? 'primary' : 'info'),
                IconColumn::make('is_active')->label('فعال')->boolean(),
                Columns::dateTime('created_at', 'ایجاد')->toggleable(),
            ])
            ->filters([
                SelectFilter::make('role')->label('نقش')->options(self::ROLES),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageUsers::route('/'),
        ];
    }
}
