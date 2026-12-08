<?php

namespace App\Filament\Admin\Resources\Devices;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Devices\Pages\ListDevices;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Device;
use App\Models\PushToken;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/** Reader devices of customers (max config hyperketab.reader.max_devices). Revoking frees a slot and stops licences. */
class DeviceResource extends Resource
{
    use SuperAdminOnly;

    public const PLATFORMS = ['ios' => 'iOS', 'android' => 'اندروید', 'web' => 'وب'];

    protected static ?string $model = Device::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDevicePhoneMobile;

    protected static string|UnitEnum|null $navigationGroup = Nav::SUPPORT;

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'دستگاه';

    protected static ?string $pluralModelLabel = 'دستگاه‌ها';

    protected static ?string $recordTitleAttribute = 'name';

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

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customer')->select('devices.*')->addSelect([
                // push token of the same device (one query, not one per row)
                'push_provider' => PushToken::query()->select('provider')
                    ->whereColumn('push_tokens.customer_id', 'devices.customer_id')
                    ->whereColumn('push_tokens.device_id', 'devices.device_id')
                    ->limit(1),
            ]))
            ->defaultSort('last_seen_at', 'desc')
            ->columns([
                TextColumn::make('customer.name')
                    ->label('مشتری')
                    ->placeholder('بی‌نام')
                    ->description(fn (Device $record): ?string => $record->customer?->phone)
                    ->url(fn (Device $record): ?string => $record->customer ? CustomerResource::getUrl('view', ['record' => $record->customer]) : null)
                    ->searchable(['name', 'phone']),
                TextColumn::make('name')
                    ->label('دستگاه')
                    ->placeholder('—')
                    ->description(fn (Device $record): string => $record->device_id)
                    ->searchable(['name', 'device_id']),
                TextColumn::make('platform')
                    ->label('سیستم‌عامل')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (?string $state): string => self::PLATFORMS[$state] ?? (string) $state)
                    ->placeholder('—'),
                Columns::dateTime('last_seen_at', 'آخرین فعالیت'),
                TextColumn::make('push_provider')
                    ->label('اعلان')
                    ->badge()
                    ->state(fn (Device $record): string => $record->push_provider ? 'روشن' : 'خاموش')
                    ->color(fn (Device $record): string => $record->push_provider ? 'success' : 'gray')
                    ->tooltip(fn (Device $record): ?string => $record->push_provider ? (PushToken::PROVIDERS[$record->push_provider] ?? $record->push_provider) : 'اعلان‌های این دستگاه خاموش است یا اپ آن قدیمی است؛ پیام‌های گروهی فقط در صندوق اعلان‌های اپ دیده می‌شوند.'),
                TextColumn::make('state')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (Device $record): string => $record->revoked_at ? 'لغوشده' : 'فعال')
                    ->color(fn (Device $record): string => $record->revoked_at ? 'danger' : 'success')
                    ->tooltip(fn (Device $record): ?string => $record->revoked_at ? 'لغو: '.Fa::dateTime($record->revoked_at) : null),
                Columns::dateTime('created_at', 'ثبت')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                TernaryFilter::make('revoked_at')
                    ->label('وضعیت')
                    ->nullable()
                    ->placeholder('همه')
                    ->trueLabel('لغوشده')
                    ->falseLabel('فعال'),
                SelectFilter::make('platform')->label('سیستم‌عامل')->options(self::PLATFORMS),
            ])
            ->recordActions([
                self::revokeAction(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('revoke')
                        ->label('لغو دسترسی')
                        ->icon(Heroicon::OutlinedNoSymbol)
                        ->color('danger')
                        ->requiresConfirmation()
                        ->deselectRecordsAfterCompletion()
                        ->action(function (Collection $records): void {
                            Device::query()->whereKey($records->modelKeys())->whereNull('revoked_at')->update(['revoked_at' => now()]);
                            Notification::make()->success()->title('دسترسی دستگاه‌های انتخاب‌شده لغو شد')->send();
                        }),
                ]),
            ]);
    }

    public static function revokeAction(): Action
    {
        return Action::make('revoke')
            ->label('لغو دسترسی')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('لغو دسترسی دستگاه')
            ->modalDescription('این دستگاه دیگر نمی‌تواند کتاب‌ها را باز کند و یک جای خالی برای دستگاه جدید آزاد می‌شود. ادامه می‌دهید؟')
            ->modalSubmitActionLabel('لغو دسترسی')
            ->visible(fn (Device $record): bool => $record->revoked_at === null)
            ->action(function (Device $record): void {
                $record->forceFill(['revoked_at' => now()])->save();
                Notification::make()->success()->title('دسترسی دستگاه لغو شد')->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDevices::route('/'),
        ];
    }
}
