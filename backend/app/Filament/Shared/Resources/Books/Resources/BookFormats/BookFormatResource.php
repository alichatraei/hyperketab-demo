<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats;

use App\Filament\Shared\Resources\Books\BookResource;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\CreateBookFormat;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Pages\EditBookFormat;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\RelationManagers\ChaptersRelationManager;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Schemas\BookFormatForm;
use App\Filament\Shared\Resources\Books\Resources\BookFormats\Tables\BookFormatsTable;
use App\Filament\Support\Fa;
use App\Models\BookFormat;
use Filament\Resources\ParentResourceRegistration;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;

/**
 * A sellable format of a book (ebook / audio / print), nested under BookResource:
 * /books/{book}/formats/create, /books/{book}/formats/{record}/edit. Listed in the book's «نسخه‌ها» tab.
 */
class BookFormatResource extends Resource
{
    protected static ?string $model = BookFormat::class;

    protected static ?string $parentResource = BookResource::class;

    protected static ?string $modelLabel = 'نسخه';

    protected static ?string $pluralModelLabel = 'نسخه‌ها';

    protected static bool $shouldRegisterNavigation = false;

    protected static bool $isGloballySearchable = false;

    public static function getParentResourceRegistration(): ?ParentResourceRegistration
    {
        // Book::formats() / BookFormat::book()
        return BookResource::asParent(static::class)
            ->relationship('formats')
            ->inverseRelationship('book');
    }

    public static function hasRecordTitle(): bool
    {
        return true;
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record ? 'نسخه '.Fa::format($record->type) : null;
    }

    public static function form(Schema $schema): Schema
    {
        return BookFormatForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BookFormatsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            ChaptersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'create' => CreateBookFormat::route('/create'),
            'edit' => EditBookFormat::route('/{record}/edit'),
        ];
    }
}
