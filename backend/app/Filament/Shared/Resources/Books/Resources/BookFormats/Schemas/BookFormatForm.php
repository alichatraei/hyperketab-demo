<?php

namespace App\Filament\Shared\Resources\Books\Resources\BookFormats\Schemas;

use App\Filament\Support\Fa;
use App\Models\BookFormat;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\Rules\Unique;
use Livewire\Component;

/**
 * Format form. Ebook files are NOT stored by Filament (storeFiles(false)): the pages hand the temporary
 * upload to ReaderCrypto, which writes only the encrypted envelope, then delete it (HandlesFormatFiles).
 */
class BookFormatForm
{
    public const EBOOK_MAX_KB = 102400;   // ~100 MB

    public const SAMPLE_MAX_KB = 20480;   // 20 MB

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('نسخه و قیمت')
                    ->icon(Heroicon::OutlinedTag)
                    ->columns(2)
                    ->schema([
                        Select::make('type')
                            ->label('نوع نسخه')
                            ->options(fn (Component $livewire, ?BookFormat $record): array => self::typeOptions($livewire, $record))
                            ->required()
                            ->native(false)
                            ->live()
                            ->disabledOn('edit')
                            ->unique(modifyRuleUsing: fn (Unique $rule, Component $livewire, ?BookFormat $record): Unique => $rule->where('book_id', self::bookId($livewire, $record)))
                            ->validationMessages(['unique' => 'این کتاب از قبل نسخه‌ای از این نوع دارد.'])
                            ->helperText(fn (string $operation): ?string => $operation === 'create' ? 'هر کتاب از هر نوع فقط یک نسخه دارد.' : null),
                        Toggle::make('is_active')
                            ->label('فعال (قابل فروش در اپ)')
                            ->default(true)
                            ->inline(false),
                        TextInput::make('price')
                            ->label('قیمت')
                            ->suffix('تومان')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->required(),
                        TextInput::make('old_price')
                            ->label('قیمت قبل از تخفیف')
                            ->suffix('تومان')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->helperText('با خط خورده نمایش داده می‌شود؛ خالی = بدون تخفیف.'),
                        TextInput::make('meta')
                            ->label('توضیح کوتاه نسخه')
                            ->maxLength(255)
                            ->placeholder(fn (Get $get): string => match ($get('type')) {
                                'audio' => 'MP3 · ۶ ساعت و ۱۲ دقیقه',
                                'print' => 'رقعی · شومیز · ۲۲۴ صفحه',
                                default => 'PDF · ۲۲۴ صفحه',
                            }),
                        TextInput::make('wc_product_id')
                            ->label('شناسه محصول ووکامرس')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->helperText('برای هماهنگی قیمت، موجودی و گزارش سفارش با سایت.'),
                        TextInput::make('stock')
                            ->label('موجودی انبار')
                            ->numeric()
                            ->integer()
                            ->helperText('خالی = بدون محدودیت.')
                            ->visible(fn (Get $get): bool => $get('type') === 'print'),
                    ]),

                Section::make('فایل کتاب الکترونیکی')
                    ->icon(Heroicon::OutlinedLockClosed)
                    ->description('فایل بلافاصله پس از ذخیره با AES-256-GCM رمزنگاری می‌شود؛ فایل اصلی روی سرور نگه داشته نمی‌شود و فقط در خواننده امن اپ باز می‌شود.')
                    ->visible(fn (Get $get): bool => $get('type') === 'ebook')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('file_status')
                            ->label('فایل کتاب')
                            ->state(fn (?BookFormat $record): string => self::ebookStatus($record))
                            ->badge()
                            ->color(fn (?BookFormat $record): string => $record?->file_path ? 'success' : 'warning')
                            ->icon(fn (?BookFormat $record) => $record?->file_path ? Heroicon::OutlinedLockClosed : Heroicon::OutlinedExclamationTriangle),
                        TextEntry::make('sample_status')
                            ->label('نمونه رایگان')
                            ->state(fn (?BookFormat $record): string => $record?->sample_path ? 'نمونه رمزنگاری شد' : 'بدون نمونه')
                            ->badge()
                            ->color(fn (?BookFormat $record): string => $record?->sample_path ? 'success' : 'gray'),
                        FileUpload::make('ebook_upload')
                            ->label(fn (?BookFormat $record): string => $record?->file_path ? 'جایگزینی فایل کتاب (PDF یا EPUB)' : 'فایل کتاب (PDF یا EPUB)')
                            ->storeFiles(false)
                            ->acceptedFileTypes(['application/pdf', 'application/epub+zip'])
                            ->rule('extensions:pdf,epub')
                            ->maxSize(self::EBOOK_MAX_KB)
                            ->previewable(false)
                            ->helperText('حداکثر ۱۰۰ مگابایت.'),
                        FileUpload::make('sample_upload')
                            ->label(fn (?BookFormat $record): string => $record?->sample_path ? 'جایگزینی نمونه رایگان (PDF)' : 'نمونه رایگان (PDF، اختیاری)')
                            ->storeFiles(false)
                            ->acceptedFileTypes(['application/pdf'])
                            ->rule('extensions:pdf')
                            ->maxSize(self::SAMPLE_MAX_KB)
                            ->previewable(false)
                            ->helperText('چند صفحه اول کتاب، با کلید جداگانه رمزنگاری می‌شود تا کلید کتاب کامل به غیرخریداران نرسد.'),
                        Toggle::make('allow_text_mode')
                            ->label('اجازه حالت متنی')
                            ->helperText('خواننده می‌تواند متن را با فونت و اندازه دلخواه بخواند.')
                            ->default(true)
                            ->columnSpanFull(),
                    ]),

                Section::make('کتاب صوتی')
                    ->icon(Heroicon::OutlinedSpeakerWave)
                    ->visible(fn (Get $get): bool => $get('type') === 'audio')
                    ->columns(2)
                    ->schema([
                        TextInput::make('duration_sec')
                            ->label('مدت کل (ثانیه)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->live(onBlur: true)
                            // once chapters exist the total is kept in sync by ChaptersRelationManager
                            ->disabled(fn (?BookFormat $record): bool => (bool) $record?->chapters()->exists())
                            ->helperText(fn (mixed $state): string => (filled($state) ? 'برابر '.Fa::duration($state).' — ' : '').'پس از افزودن فصل‌ها، از جمع مدت فصل‌ها حساب می‌شود.'),
                        TextInput::make('sample_sec')
                            ->label('مدت نمونه رایگان (ثانیه)')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->default(300)
                            ->required()
                            ->helperText('بخش ابتدایی فصل اول که بدون خرید پخش می‌شود.'),
                        Text::make(fn (string $operation): string => $operation === 'create'
                            ? 'پس از ذخیره، فصل‌های صوتی را در همین صفحه اضافه کنید.'
                            : 'فصل‌ها و فایل‌های صوتی در بخش «فصل‌های صوتی» پایین همین صفحه مدیریت می‌شوند.')
                            ->color('gray')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    public static function ebookStatus(?BookFormat $record): string
    {
        if (! $record?->file_path) {
            return 'هنوز فایلی بارگذاری نشده است';
        }

        return 'فایل رمزنگاری شد · '.Fa::megabytes($record->file_size).' · '.strtoupper((string) $record->file_kind);
    }

    /** @return array<string, string> types this book does not have yet (plus the record's own type) */
    public static function typeOptions(Component $livewire, ?BookFormat $record): array
    {
        $taken = BookFormat::query()
            ->where('book_id', self::bookId($livewire, $record))
            ->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))
            ->pluck('type')
            ->all();

        return array_diff_key(Fa::FORMATS, array_flip($taken));
    }

    public static function bookId(Component $livewire, ?BookFormat $record): ?int
    {
        if ($record?->book_id) {
            return (int) $record->book_id;
        }

        return method_exists($livewire, 'getParentRecord') ? $livewire->getParentRecord()?->getKey() : null;
    }
}
