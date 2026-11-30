<?php

namespace App\Filament\Shared\Resources\Books\Tables;

use App\Filament\Shared\Resources\Books\BookResource;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Models\Book;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BooksTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['category', 'formats']))
            ->defaultSort('updated_at', 'desc')
            ->columns([
                ImageColumn::make('cover_path')
                    ->label('جلد')
                    ->disk('public')
                    ->imageWidth(40)
                    ->imageHeight(56),
                TextColumn::make('title')
                    ->label('عنوان')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Book $record): ?string => $record->category?->name)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('author')
                    ->label('نویسنده')
                    ->searchable()
                    ->placeholder('—')
                    ->toggleable(),
                TextColumn::make('formats.type')
                    ->label('نسخه‌ها')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => Fa::format($state))
                    ->color(fn (?string $state): string => Fa::FORMAT_COLORS[$state] ?? 'gray')
                    ->placeholder('بدون نسخه'),
                TextColumn::make('prices')
                    ->label('قیمت')
                    ->state(fn (Book $record): array => $record->formats
                        ->sortBy(fn ($f) => array_search($f->type, array_keys(Fa::FORMATS), true))
                        ->map(fn ($f): string => Fa::format($f->type).': '.Fa::toman($f->price))
                        ->values()
                        ->all())
                    ->listWithLineBreaks()
                    ->placeholder('—'),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => BookResource::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => BookResource::STATUS_COLORS[$state] ?? 'gray')
                    ->sortable(),
                Columns::dateTime('updated_at', 'آخرین تغییر'),
            ])
            ->filters([
                SelectFilter::make('category_id')
                    ->label('دسته‌بندی')
                    ->relationship('category', 'name')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('status')
                    ->label('وضعیت')
                    ->options(BookResource::STATUSES),
                SelectFilter::make('format')
                    ->label('نسخه')
                    ->options(Fa::FORMATS)
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $q, string $type) => $q->whereHas('formats', fn (Builder $f) => $f->where('type', $type)),
                    )),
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
}
