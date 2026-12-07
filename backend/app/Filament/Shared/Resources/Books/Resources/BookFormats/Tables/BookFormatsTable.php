<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats\Tables;

use App\Filament\Shared\Resources\Books\Resources\BookFormats\Schemas\BookFormatForm;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Models\BookFormat;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BookFormatsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->withCount('chapters'))
            ->defaultSort('type')
            ->paginated(false)
            ->emptyStateHeading('هنوز نسخه‌ای اضافه نشده است')
            ->emptyStateDescription('نسخه الکترونیکی، صوتی یا چاپی این کتاب را اضافه کنید.')
            ->columns([
                TextColumn::make('type')
                    ->label('نوع')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Fa::format($state))
                    ->color(fn (string $state): string => Fa::FORMAT_COLORS[$state] ?? 'gray'),
                Columns::toman('price', 'قیمت'),
                Columns::toman('old_price', 'قیمت قبلی')->toggleable(),
                TextColumn::make('meta')->label('توضیح')->placeholder('—'),
                TextColumn::make('content')
                    ->label('محتوا')
                    ->state(fn (BookFormat $record): string => match ($record->type) {
                        'ebook' => BookFormatForm::ebookStatus($record).($record->sample_path ? ' · با نمونه' : '')
                            .($record->file_path ? ' · وب: '.BookFormatForm::webStatus($record) : ''),
                        'audio' => Fa::digits($record->chapters_count).' فصل'.($record->duration_sec ? ' · '.Fa::duration($record->duration_sec) : '').($record->sample_path ? ' · با نمونه' : ''),
                        'print' => $record->stock === null ? 'موجودی نامحدود' : 'موجودی: '.Fa::number($record->stock),
                        'summary' => 'در اپ «به‌زودی» نمایش داده می‌شود',
                        default => '—',
                    })
                    ->color(fn (BookFormat $record): ?string => $record->type === 'ebook' && ! $record->file_path ? 'warning' : null),
                IconColumn::make('is_active')->label('فعال')->boolean(),
                TextColumn::make('wc_product_id')->label('ووکامرس')->placeholder('—')->toggleable(isToggledHiddenByDefault: true),
                Columns::dateTime('updated_at', 'آخرین تغییر')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
