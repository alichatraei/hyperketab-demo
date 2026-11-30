<?php

namespace App\Filament\Shared\Resources\Books;

use App\Filament\Shared\Resources\Books\Pages\CreateBook;
use App\Filament\Shared\Resources\Books\Pages\EditBook;
use App\Filament\Shared\Resources\Books\Pages\ListBooks;
use App\Filament\Shared\Resources\Books\RelationManagers\FormatsRelationManager;
use App\Filament\Shared\Resources\Books\Schemas\BookForm;
use App\Filament\Shared\Resources\Books\Tables\BooksTable;
use App\Filament\Support\Nav;
use App\Models\Book;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** Books — registered in both panels (admin + content). Formats/files/chapters live in the nested BookFormatResource. */
class BookResource extends Resource
{
    public const STATUSES = ['draft' => 'پیش‌نویس', 'published' => 'منتشرشده'];

    public const STATUS_COLORS = ['draft' => 'gray', 'published' => 'success'];

    protected static ?string $model = Book::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = Nav::CATALOG;

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'کتاب';

    protected static ?string $pluralModelLabel = 'کتاب‌ها';

    protected static ?string $recordTitleAttribute = 'title';

    public static function getGloballySearchableAttributes(): array
    {
        return ['title', 'author', 'isbn'];
    }

    public static function form(Schema $schema): Schema
    {
        return BookForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BooksTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            FormatsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBooks::route('/'),
            'create' => CreateBook::route('/create'),
            'edit' => EditBook::route('/{record}/edit'),
        ];
    }
}
