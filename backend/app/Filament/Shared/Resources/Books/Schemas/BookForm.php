<?php

namespace App\Filament\Shared\Resources\Books\Schemas;

use App\Filament\Shared\Resources\Books\BookResource;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

class BookForm
{
    /** Persian-friendly slug: keeps Persian letters, «بوف کور» → «بوف-کور». */
    public static function slug(?string $title): string
    {
        return Str::slug(str_replace("\u{200C}", '', (string) $title), '-', null);
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Callout::make('نسخه‌ها پس از ذخیره')
                    ->description('پس از ذخیره کتاب، در زبانه «نسخه‌ها» نسخه الکترونیکی (PDF/EPUB)، صوتی یا چاپی را با قیمت و فایل اضافه کنید.')
                    ->info()
                    ->visibleOn('create')
                    ->columnSpanFull(),

                Group::make([
                    Section::make('مشخصات کتاب')
                        ->icon(Heroicon::OutlinedBookOpen)
                        ->columns(2)
                        ->schema([
                            TextInput::make('title')
                                ->label('عنوان')
                                ->required()
                                ->maxLength(255)
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state, string $operation): void {
                                    if ($operation !== 'create') {
                                        return;
                                    }
                                    // keep following the title until the slug is edited by hand
                                    if (filled($get('slug')) && $get('slug') !== self::slug($old)) {
                                        return;
                                    }
                                    $set('slug', self::slug($state));
                                })
                                ->columnSpanFull(),
                            TextInput::make('slug')
                                ->label('نامک (slug)')
                                ->helperText('از روی عنوان ساخته می‌شود؛ در نشانی کتاب استفاده می‌شود.')
                                ->required()
                                ->maxLength(255)
                                ->unique()
                                ->rule('regex:/^[\pL\pN\-]+$/u')
                                ->columnSpanFull(),
                            TextInput::make('author')->label('نویسنده')->maxLength(255),
                            TextInput::make('translator')->label('مترجم')->maxLength(255),
                            TextInput::make('narrator')->label('گوینده')->maxLength(255)->helperText('برای نسخه صوتی'),
                            TextInput::make('publisher')->label('ناشر')->maxLength(255),
                            TextInput::make('year')
                                ->label('سال انتشار (شمسی)')
                                ->numeric()
                                ->integer()
                                ->minValue(1200)
                                ->maxValue(1500)
                                ->placeholder('1403'),
                            TextInput::make('isbn')->label('شابک (ISBN)')->maxLength(32),
                            TextInput::make('pages')->label('تعداد صفحه')->numeric()->integer()->minValue(1),
                        ]),

                    Section::make('معرفی کتاب')
                        ->icon(Heroicon::OutlinedDocumentText)
                        ->schema([
                            Textarea::make('description')
                                ->hiddenLabel()
                                ->rows(8)
                                ->placeholder('خلاصه و معرفی کتاب که در صفحه کتاب در اپ نمایش داده می‌شود.'),
                        ]),
                ])->columnSpan(['lg' => 2]),

                Group::make([
                    Section::make('انتشار')
                        ->icon(Heroicon::OutlinedGlobeAlt)
                        ->schema([
                            Select::make('status')
                                ->label('وضعیت')
                                ->options(BookResource::STATUSES)
                                ->default('draft')
                                ->required()
                                ->native(false)
                                ->helperText('فقط کتاب‌های «منتشرشده» در اپ دیده می‌شوند.'),
                            Select::make('category_id')
                                ->label('دسته‌بندی')
                                ->relationship('category', 'name')
                                ->searchable()
                                ->preload(),
                            TagsInput::make('tags')
                                ->label('برچسب‌ها')
                                ->placeholder('برچسب جدید + Enter')
                                ->splitKeys(['Tab', ',', '،']),
                            TextInput::make('wc_product_id')
                                ->label('شناسه محصول ووکامرس')
                                ->numeric()
                                ->integer()
                                ->minValue(1)
                                ->helperText('محصول متناظر در سایت (اختیاری).'),
                        ]),

                    Section::make('جلد')
                        ->icon(Heroicon::OutlinedPhoto)
                        ->schema([
                            FileUpload::make('cover_path')
                                ->hiddenLabel()
                                ->image()
                                ->disk('public')
                                ->directory('covers')
                                ->visibility('public')
                                ->maxSize(4096)
                                ->imageEditor()
                                ->helperText('JPG/PNG/WebP، حداکثر ۴ مگابایت، ترجیحاً ۲:۳.'),
                        ]),
                ])->columnSpan(['lg' => 1]),
            ]);
    }
}
