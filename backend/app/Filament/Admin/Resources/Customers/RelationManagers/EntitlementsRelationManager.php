<?php

namespace App\Filament\Admin\Resources\Customers\RelationManagers;

use App\Filament\Support\Columns;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Entitlement;
use BackedEnum;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

/**
 * «کتابخانه دیجیتال»: the customer's ebooks and audiobooks. An admin can give an edition without an order (a gift,
 * a make-good, a colleague's copy): it opens in the app like a bought one, and who gave it and why stay on the row.
 * Only given editions can be taken back here; bought ones belong to their order.
 */
class EntitlementsRelationManager extends RelationManager
{
    protected static string $relationship = 'entitlements';

    protected static ?string $title = 'کتابخانه دیجیتال';

    protected static ?string $modelLabel = 'کتاب';

    protected static ?string $pluralModelLabel = 'کتاب‌ها';

    protected static string|BackedEnum|null $icon = Heroicon::OutlinedBookOpen;

    private const FORMATS = ['ebook' => 'الکترونیک', 'audio' => 'صوتی'];

    public function isReadOnly(): bool
    {
        return false;
    }

    /** books with an ebook (file uploaded) or audiobook (chapters uploaded); on sale or not */
    private static function givableBooks()
    {
        return Book::query()->whereHas('formats', fn ($f) => $f->whereIn('type', array_keys(self::FORMATS))->ready());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('book_id')
                    ->label('کتاب')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => self::givableBooks()
                        ->where(fn ($q) => $q->where('title', 'like', "%{$search}%")->orWhere('author', 'like', "%{$search}%"))
                        ->orderBy('title')->limit(30)->pluck('title', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Book::find($value)?->title)
                    ->helperText('فقط کتاب‌هایی که فایل الکترونیک یا فصل صوتی دارند.')
                    ->required()
                    ->live()
                    ->afterStateUpdated(fn (Set $set) => $set('format', null))
                    ->columnSpanFull(),
                Select::make('format')
                    ->label('نسخه')
                    ->options(fn (Get $get): array => $get('book_id')
                        ? BookFormat::where('book_id', $get('book_id'))->whereIn('type', array_keys(self::FORMATS))->ready()->pluck('type')
                            ->mapWithKeys(fn (string $t): array => [$t => self::FORMATS[$t]])->all()
                        : [])
                    ->required()
                    ->rule(fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get): void {
                        $owned = Entitlement::where('customer_id', $this->getOwnerRecord()->getKey())
                            ->where('book_id', $get('book_id'))->where('format', $value)->exists();
                        if ($owned) {
                            $fail('این نسخه از قبل در کتابخانه این مشتری هست.');
                        }
                    }),
                TextInput::make('note')
                    ->label('توضیح')
                    ->placeholder('مثلاً هدیه، جبران مشکل خرید')
                    ->maxLength(255),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['book', 'order', 'grantedBy']))
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('هنوز کتاب دیجیتالی ندارد')
            ->columns([
                TextColumn::make('book.title')->label('کتاب')->searchable()->weight(FontWeight::SemiBold),
                TextColumn::make('format')->label('نسخه')->badge()
                    ->formatStateUsing(fn (string $state): string => self::FORMATS[$state] ?? $state)
                    ->color(fn (string $state): string => $state === 'audio' ? 'info' : 'success'),
                TextColumn::make('source')->label('از کجا')
                    ->state(fn (Entitlement $record): string => $record->order_id
                        ? 'سفارش '.($record->order?->number ?? '#'.$record->order_id)
                        : 'داده‌شده توسط '.($record->grantedBy?->name ?? 'مدیر')),
                TextColumn::make('note')->label('توضیح')->placeholder('—')->limit(40)->toggleable(),
                Columns::dateTime('created_at', 'تاریخ'),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('افزودن کتاب به کتابخانه')
                    ->icon(Heroicon::OutlinedGift)
                    ->modalHeading('دادن کتاب دیجیتال به این مشتری')
                    ->modalDescription('کتاب مثل یک خرید در کتابخانه اپ مشتری می‌آید و می‌تواند آن را بخواند یا گوش کند. سفارش و پرداختی ثبت نمی‌شود.')
                    ->modalSubmitActionLabel('افزودن')
                    ->createAnother(false)
                    ->mutateDataUsing(fn (array $data): array => [...$data, 'order_id' => null, 'granted_by' => Auth::id()])
                    ->successNotificationTitle('کتاب به کتابخانه مشتری اضافه شد'),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->label('برداشتن')
                    ->visible(fn (Entitlement $record): bool => $record->order_id === null)
                    ->modalHeading('برداشتن کتاب از کتابخانه مشتری')
                    ->modalDescription('مشتری دیگر نمی‌تواند این نسخه را باز کند. کتاب‌های خریداری‌شده این‌جا برداشته نمی‌شوند.')
                    ->successNotificationTitle('کتاب از کتابخانه مشتری برداشته شد'),
            ]);
    }
}
