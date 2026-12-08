<?php

namespace App\Filament\Admin\Resources\Campaigns\RelationManagers;

use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Models\CampaignRecipient;
use BackedEnum;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** the send log: one row per customer, what each channel did */
class RecipientsRelationManager extends RelationManager
{
    protected static string $relationship = 'recipientRows';

    protected static ?string $title = 'گیرندگان';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedUsers;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord->started_at !== null;
    }

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('customer:id,name,phone'))
            ->defaultSort('id')
            ->poll('15s')
            ->columns([
                TextColumn::make('customer.name')
                    ->label('مشتری')
                    ->placeholder('بی‌نام')
                    ->description(fn (CampaignRecipient $record): ?string => $record->customer?->phone ? Fa::digits($record->customer->phone) : null)
                    ->url(fn (CampaignRecipient $record): ?string => $record->customer ? CustomerResource::getUrl('view', ['record' => $record->customer]) : null)
                    ->searchable(['name', 'phone']),
                TextColumn::make('push_status')
                    ->label('اعلان')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => CampaignRecipient::PUSH_STATUSES[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => CampaignRecipient::COLORS[$state] ?? 'gray')
                    ->description(fn (CampaignRecipient $record): ?string => $record->push_devices > 1 ? Fa::digits($record->push_devices).' دستگاه' : null),
                Columns::dateTime('opened_at', 'باز شد'),
                TextColumn::make('sms_status')
                    ->label('پیامک')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state): string => CampaignRecipient::SMS_STATUSES[$state] ?? (string) $state)
                    ->color(fn (?string $state): string => CampaignRecipient::COLORS[$state] ?? 'gray'),
                TextColumn::make('error')
                    ->label('خطا')
                    ->placeholder('—')
                    ->limit(60)
                    ->tooltip(fn (CampaignRecipient $record): ?string => $record->error)
                    ->color('danger')
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('push_status')->label('اعلان')->options(CampaignRecipient::PUSH_STATUSES),
                SelectFilter::make('sms_status')->label('پیامک')->options(CampaignRecipient::SMS_STATUSES),
            ]);
    }
}
