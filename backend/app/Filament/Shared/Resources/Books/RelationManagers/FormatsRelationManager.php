<?php

namespace App\Filament\Shared\Resources\Books\RelationManagers;

use App\Filament\Shared\Resources\Books\Resources\BookFormats\BookFormatResource;
use App\Filament\Support\Fa;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** «نسخه‌ها» tab of a book: table of book_formats; create/edit open the nested BookFormatResource pages. */
class FormatsRelationManager extends RelationManager
{
    protected static string $relationship = 'formats';

    protected static ?string $relatedResource = BookFormatResource::class;

    protected static ?string $title = 'نسخه‌ها';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedSquare3Stack3d;

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return Fa::digits($ownerRecord->formats()->count());
    }

    public function table(Table $table): Table
    {
        return $table
            ->headerActions([
                CreateAction::make()
                    ->label('افزودن نسخه')
                    // one row per type (ebook / audio / print)
                    ->visible(fn (): bool => $this->getOwnerRecord()->formats()->count() < count(Fa::FORMATS)),
            ]);
    }
}
