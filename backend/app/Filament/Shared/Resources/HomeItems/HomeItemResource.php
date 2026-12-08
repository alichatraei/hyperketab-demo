<?php

namespace App\Filament\Shared\Resources\HomeItems;

use App\Filament\Shared\Resources\HomeItems\Pages\ManageHomeItems;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Book;
use App\Models\HomeItem;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * «بنرها و جایگاه‌ها»: the app's home screen — the top slider and four in-scroll slots, each item with its own
 * schedule (GET /api/v1/home). Shared by both panels.
 */
class HomeItemResource extends Resource
{
    public const HELP = 'ترتیب صفحه اصلی اپ از بالا به پایین: اسلایدر بالای صفحه ← دسته‌بندی‌ها ← جایگاه ۱ ← پیشنهاد برای شما و پرفروش‌های هفته ← جایگاه ۲ ← کتاب‌های صوتی ← جایگاه ۳ ← تازه‌های نشر ← جایگاه ۴. در هر جایگاه می‌توانید یک یا چند بنر تصویری یا ردیف کتاب‌های یک دسته بگذارید؛ هر مورد فقط در بازه زمانی خودش دیده می‌شود، پس می‌توانید بنرهای مناسبت‌های مختلف را از قبل بچینید. تا وقتی برای اسلایدر بنری فعال نباشد، اپ اسلایدهای خودکار خودش (تخفیف‌ها، صوتی، چاپی) را نشان می‌دهد. ترتیب موارد با کشیدن ردیف‌ها در جدول عوض می‌شود. تغییرها حداکثر تا یک دقیقه بعد در اپ دیده می‌شوند.';

    protected static ?string $model = HomeItem::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhoto;

    protected static string|UnitEnum|null $navigationGroup = Nav::HOME;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'بنرها و جایگاه‌ها';

    protected static ?string $modelLabel = 'مورد صفحه اصلی';

    protected static ?string $pluralModelLabel = 'بنرها و جایگاه‌های صفحه اصلی';

    protected static ?string $slug = 'home-items';

    protected static bool $isGloballySearchable = false;

    private static function isBanner(Get $get): bool
    {
        return $get('placement') === 'slider' || $get('kind') !== 'books';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Callout::make('جایگاه‌ها در صفحه اصلی اپ')->description(self::HELP)->info()->columnSpanFull(),
                Select::make('placement')
                    ->label('جایگاه')
                    ->options(HomeItem::PLACEMENTS)
                    ->default('slider')
                    ->required()
                    ->native(false)
                    ->live(),
                Select::make('kind')
                    ->label('نوع')
                    ->options(HomeItem::KINDS)
                    ->default('banner')
                    ->required()
                    ->native(false)
                    ->live()
                    ->helperText('اسلایدر بالای صفحه فقط بنر تصویری می‌گیرد.')
                    ->disabled(fn (Get $get): bool => $get('placement') === 'slider')
                    ->dehydrated(),
                FileUpload::make('image_path')
                    ->label('تصویر بنر')
                    ->image()
                    ->disk('public')
                    ->directory('home')
                    ->visibility('public')
                    ->maxSize(4096)
                    // the slider is a fixed 2:1 frame; slot banners keep their own shape (the app reads it from the file)
                    ->imageAspectRatio(fn (Get $get): ?string => $get('placement') === 'slider' ? '2:1' : null)
                    ->automaticallyCropImagesToAspectRatio(fn (Get $get): bool => $get('placement') === 'slider')
                    ->automaticallyResizeImagesMode('contain')
                    ->automaticallyResizeImagesToWidth('1600')
                    ->automaticallyUpscaleImagesWhenResizing(false)
                    ->imageEditor()
                    ->required(fn (Get $get): bool => self::isBanner($get))
                    ->visible(fn (Get $get): bool => self::isBanner($get))
                    ->helperText(fn (Get $get): string => $get('placement') === 'slider'
                        ? 'نسبت ۲ به ۱، مثلاً ۱۶۰۰×۸۰۰ پیکسل؛ تصویر با نسبت دیگر خودکار بریده می‌شود. JPG، PNG یا WebP تا ۴ مگابایت. متن‌های مهم را از لبه‌ها دور نگه دارید.'
                        : 'هر نسبتی پذیرفته است و در اپ تمام‌عرض با همان نسبت نمایش داده می‌شود؛ پیشنهاد: ۳ به ۱، مثلاً ۱۵۰۰×۵۰۰ پیکسل. JPG، PNG یا WebP تا ۴ مگابایت.')
                    ->columnSpanFull(),
                TextInput::make('title')
                    ->label(fn (Get $get): string => self::isBanner($get) ? 'عنوان بنر' : 'عنوان ردیف')
                    ->maxLength(120)
                    ->placeholder(fn (Get $get): string => self::isBanner($get) ? 'مثلاً «جشنواره یلدا»' : 'خالی = نام دسته')
                    ->helperText(fn (Get $get): ?string => self::isBanner($get)
                        ? 'روی تصویر نوشته نمی‌شود؛ برای شناختن بنر در همین فهرست و برای صفحه‌خوان نابینایان است.'
                        : 'بالای ردیف کتاب‌ها، با دکمه «مشاهده همه» که دسته را باز می‌کند.')
                    ->columnSpanFull(),
                Select::make('link_type')
                    ->label('لمس بنر چه چیزی را باز کند؟')
                    ->options(HomeItem::LINKS)
                    ->default('book')
                    ->required()
                    ->native(false)
                    ->live()
                    ->visible(fn (Get $get): bool => self::isBanner($get)),
                Select::make('book_id')
                    ->label('کتاب')
                    ->relationship('book', 'title', fn (Builder $query) => $query->published())
                    ->getOptionLabelFromRecordUsing(fn (Book $record): string => trim($record->title.' — '.$record->author, ' —'))
                    ->searchable(['title', 'author'])
                    ->required(fn (Get $get): bool => self::isBanner($get) && $get('link_type') === 'book')
                    ->visible(fn (Get $get): bool => self::isBanner($get) && $get('link_type') === 'book')
                    ->helperText('اگر کتاب از فروش خارج شود، این بنر خودکار پنهان می‌شود.'),
                Select::make('category_id')
                    ->label('دسته‌بندی')
                    ->relationship('category', 'name')
                    ->searchable()
                    ->preload()
                    ->required(fn (Get $get): bool => ! self::isBanner($get) || $get('link_type') === 'category')
                    ->visible(fn (Get $get): bool => ! self::isBanner($get) || $get('link_type') === 'category')
                    ->helperText(fn (Get $get): ?string => self::isBanner($get) ? null : 'پرفروش‌ترین کتاب‌های این دسته در یک ردیف افقی نمایش داده می‌شوند.'),
                TextInput::make('url')
                    ->label('نشانی صفحه')
                    ->url()
                    ->startsWith(['https://'])
                    ->maxLength(500)
                    ->placeholder('https://hyperketab.com/...')
                    ->required(fn (Get $get): bool => self::isBanner($get) && $get('link_type') === 'url')
                    ->visible(fn (Get $get): bool => self::isBanner($get) && $get('link_type') === 'url')
                    ->helperText('در مرورگر باز می‌شود.'),
                Toggle::make('is_active')->label('فعال')->default(true)->inline(false)->columnSpanFull(),
                DateTimePicker::make('starts_at')
                    ->label('شروع نمایش')
                    ->seconds(false)
                    ->timezone(Fa::TIMEZONE)
                    ->helperText('خالی = از همین حالا'),
                DateTimePicker::make('ends_at')
                    ->label('پایان نمایش')
                    ->seconds(false)
                    ->timezone(Fa::TIMEZONE)
                    ->after('starts_at')
                    ->helperText('خالی = بدون تاریخ پایان'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['book:id,title', 'category:id,name']))
            ->description(self::HELP)
            ->defaultGroup(Group::make('placement')
                ->label('جایگاه')
                ->getTitleFromRecordUsing(fn (HomeItem $record): string => HomeItem::PLACEMENTS[$record->placement] ?? $record->placement))
            ->groupingSettingsHidden()
            ->reorderable('sort')
            ->defaultSort('sort')
            ->emptyStateHeading('هنوز چیزی در صفحه اصلی قرار نگرفته')
            ->emptyStateDescription('تا وقتی اسلایدی اضافه نکنید، اپ اسلایدهای خودکار خودش را نشان می‌دهد.')
            ->columns([
                ImageColumn::make('image_path')
                    ->label('تصویر')
                    ->disk('public')
                    ->visibility('public')
                    ->imageHeight(48),
                TextColumn::make('what')
                    ->label('محتوا')
                    ->state(fn (HomeItem $record): string => self::describe($record))
                    ->description(fn (HomeItem $record): ?string => self::describeLink($record))
                    ->wrap(),
                TextColumn::make('window')
                    ->label('زمان نمایش')
                    ->state(fn (HomeItem $record): string => match (true) {
                        ! $record->starts_at && ! $record->ends_at => 'همیشه',
                        default => ($record->starts_at ? 'از '.Fa::dateTime($record->starts_at) : 'از حالا')
                            .' '.($record->ends_at ? 'تا '.Fa::dateTime($record->ends_at) : 'بدون پایان'),
                    }),
                TextColumn::make('live')
                    ->label('وضعیت اکنون')
                    ->badge()
                    ->state(fn (HomeItem $record): string => self::status($record))
                    ->color(fn (HomeItem $record): string => match (self::status($record)) {
                        'در حال نمایش' => 'success',
                        'زمان‌بندی‌شده' => 'info',
                        default => 'gray',
                    }),
                ToggleColumn::make('is_active')->label('فعال'),
            ])
            ->filters([
                SelectFilter::make('placement')->label('جایگاه')->options(HomeItem::PLACEMENTS),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function describe(HomeItem $item): string
    {
        if ($item->kind === 'books') {
            $name = $item->category?->name ?? 'دسته حذف‌شده';

            return 'ردیف کتاب‌های «'.$name.'»'.($item->title && $item->title !== $name ? ' با عنوان «'.$item->title.'»' : '');
        }

        return $item->title ?: 'بنر بدون عنوان';
    }

    public static function describeLink(HomeItem $item): ?string
    {
        if ($item->kind === 'books') {
            return null;
        }

        return match ($item->link_type) {
            'book' => $item->book ? 'لینک به کتاب «'.$item->book->title.'»' : 'کتاب حذف شده؛ نمایش داده نمی‌شود',
            'category' => $item->category ? 'لینک به دسته «'.$item->category->name.'»' : 'دسته حذف شده؛ نمایش داده نمی‌شود',
            'url' => 'لینک به '.$item->url,
            default => 'بدون لینک',
        };
    }

    public static function status(HomeItem $item): string
    {
        return match (true) {
            ! $item->is_active => 'غیرفعال',
            $item->isLive() => 'در حال نمایش',
            $item->starts_at && $item->starts_at->isFuture() => 'زمان‌بندی‌شده',
            default => 'تمام‌شده',
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageHomeItems::route('/'),
        ];
    }
}
