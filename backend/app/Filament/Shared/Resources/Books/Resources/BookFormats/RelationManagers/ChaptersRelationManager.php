<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats\RelationManagers;

use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Models\AudioChapter;
use App\Models\BookFormat;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/**
 * «فصل‌های صوتی» of an audio format. Files go to the private disk (config hyperketab.reader.disk) under
 * audio/{book_id}/{format_id}/ and are streamed to owners by the API — never public.
 */
class ChaptersRelationManager extends RelationManager
{
    protected static string $relationship = 'chapters';

    protected static ?string $title = 'فصل‌های صوتی';

    protected static ?string $modelLabel = 'فصل';

    protected static ?string $pluralModelLabel = 'فصل‌ها';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedMusicalNote;

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof BookFormat && $ownerRecord->type === 'audio';
    }

    public static function disk(): string
    {
        return (string) config('hyperketab.reader.disk');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('title')
                    ->label('عنوان فصل')
                    ->required()
                    ->maxLength(255)
                    ->columnSpanFull(),
                TextInput::make('sort')
                    ->label('ترتیب')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->required()
                    ->default(fn (): int => ((int) $this->getOwnerRecord()->chapters()->reorder()->max('sort')) + 1),
                TextInput::make('duration_sec')
                    ->label('مدت (ثانیه)')
                    ->numeric()
                    ->integer()
                    ->minValue(0)
                    ->required()
                    ->live(onBlur: true)
                    ->helperText(fn (mixed $state): ?string => filled($state) ? 'برابر '.Fa::duration($state) : null),
                FileUpload::make('file_path')
                    ->label('فایل صوتی')
                    ->disk(self::disk())
                    ->directory(fn (): string => 'audio/'.$this->getOwnerRecord()->book_id.'/'.$this->getOwnerRecord()->getKey())
                    ->visibility('private')
                    ->acceptedFileTypes(['audio/*'])
                    ->maxSize(204800)
                    ->previewable(false)
                    ->downloadable(false)
                    ->openable(false)
                    ->helperText('MP3 یا M4A، حداکثر ۲۰۰ مگابایت. روی دیسک خصوصی ذخیره می‌شود.')
                    ->columnSpanFull(),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->defaultSort('sort')
            ->reorderable('sort')
            ->paginated(false)
            ->emptyStateHeading('هنوز فصلی اضافه نشده است')
            ->columns([
                TextColumn::make('sort')->label('#')->formatStateUsing(fn ($state): string => Fa::digits($state)),
                TextColumn::make('title')->label('عنوان')->searchable(),
                TextColumn::make('duration_sec')->label('مدت')->formatStateUsing(fn ($state): string => Fa::duration($state)),
                IconColumn::make('has_file')
                    ->label('فایل')
                    ->state(fn (AudioChapter $record): bool => filled($record->file_path))
                    ->boolean(),
                Columns::dateTime('updated_at', 'آخرین تغییر')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('افزودن فصل')
                    ->after(fn () => $this->syncDuration()),
            ])
            ->recordActions([
                EditAction::make()
                    // file_path is $hidden on the model, so attributesToArray() leaves it out — put it back
                    ->mutateRecordDataUsing(fn (array $data, AudioChapter $record): array => [...$data, 'file_path' => $record->file_path])
                    ->using(function (AudioChapter $record, array $data): AudioChapter {
                        $old = $record->file_path;
                        $record->update($data);
                        if ($old && $old !== $record->file_path) {
                            Storage::disk(self::disk())->delete($old);
                        }

                        return $record;
                    })
                    ->after(fn () => $this->syncDuration()),
                DeleteAction::make()
                    ->after(function (AudioChapter $record): void {
                        if ($record->file_path) {
                            Storage::disk(self::disk())->delete($record->file_path);
                        }
                        $this->syncDuration();
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->after(function (Collection $records): void {
                            Storage::disk(self::disk())->delete($records->pluck('file_path')->filter()->all());
                            $this->syncDuration();
                        }),
                ]),
            ]);
    }

    /** keep book_formats.duration_sec = sum of the chapters */
    protected function syncDuration(): void
    {
        /** @var BookFormat $format */
        $format = $this->getOwnerRecord();
        $format->forceFill(['duration_sec' => (int) $format->chapters()->reorder()->sum('duration_sec') ?: null])->save();
    }
}
