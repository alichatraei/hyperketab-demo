<?php

namespace App\Filament\Admin\Resources\Campaigns;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Admin\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Admin\Resources\Campaigns\Pages\EditCampaign;
use App\Filament\Admin\Resources\Campaigns\Pages\ListCampaigns;
use App\Filament\Admin\Resources\Campaigns\Pages\ViewCampaign;
use App\Filament\Admin\Resources\Campaigns\RelationManagers\RecipientsRelationManager;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Book;
use App\Models\Campaign;
use App\Models\Category;
use App\Models\Customer;
use App\Services\Campaigns\Audience;
use App\Services\Sms\BulkSms;
use App\Support\Digits;
use BackedEnum;
use Closure;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * «پیام‌های گروهی»: a push (also kept in the app's bell) and/or an SMS to a segment of app customers, sent now or at
 * a set time by the hk:send-campaigns cron. Only in /admin — SMS costs money.
 */
class CampaignResource extends Resource
{
    use SuperAdminOnly;

    public const HELP = 'پیام را بنویسید و گروه مخاطب را انتخاب کنید و «ذخیره پیش‌نویس» را بزنید. در صفحه پیام، با «ارسال آزمایشی» آن را برای یک مشتری (مثلاً خودتان) بفرستید و بعد با «ارسال» آن را بفرستید یا برای زمان مشخص‌شده زمان‌بندی کنید. «اعلان اپ» روی گوشی مشتریانی که اعلان را روشن کرده‌اند نمایش داده می‌شود و برای همه مشتریان گروه در صندوق اعلان‌های اپ (زنگوله) می‌ماند. لمس اعلان، کتاب یا دسته‌ای را که انتخاب کرده‌اید باز می‌کند. پیامک هزینه دارد و فقط بین ساعت‌های مجاز ارسال می‌شود.';

    protected static ?string $model = Campaign::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static string|UnitEnum|null $navigationGroup = Nav::MESSAGES;

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'پیام‌های گروهی';

    protected static ?string $modelLabel = 'پیام گروهی';

    protected static ?string $pluralModelLabel = 'پیام‌های گروهی';

    protected static ?string $recordTitleAttribute = 'title';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationBadge(): ?string
    {
        $busy = Campaign::query()->whereIn('status', ['scheduled', 'sending'])->count();

        return $busy ? Fa::digits($busy) : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'زمان‌بندی‌شده یا در حال ارسال';
    }

    public static function canEdit(Model $record): bool
    {
        return $record instanceof Campaign && $record->isEditable();
    }

    public static function canDelete(Model $record): bool
    {
        return $record instanceof Campaign && $record->status === 'draft';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Callout::make('ارسال پیام به گروهی از مشتریان')->description(self::HELP)->info(),

                Section::make('پیام')
                    ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                    ->columns(2)
                    ->schema([
                        TextInput::make('title')
                            ->label('عنوان')
                            ->required()
                            ->maxLength(60)
                            ->placeholder('مثلاً «۳۰٪ تخفیف کتاب‌های صوتی»')
                            ->helperText('سطر اول و پررنگ اعلان.')
                            ->columnSpanFull(),
                        Textarea::make('body')
                            ->label('متن')
                            ->required()
                            ->maxLength(240)
                            ->rows(3)
                            ->helperText('روی گوشی معمولاً دو سطر اول دیده می‌شود؛ متن کامل در صندوق اعلان‌های اپ می‌ماند.')
                            ->columnSpanFull(),
                        Select::make('link_type')
                            ->label('لمس اعلان چه چیزی را باز کند؟')
                            ->options(Campaign::LINKS)
                            ->default('none')
                            ->required()
                            ->native(false)
                            ->live(),
                        Select::make('book_id')
                            ->label('کتاب')
                            ->relationship('book', 'title', fn (Builder $query) => $query->published())
                            ->getOptionLabelFromRecordUsing(fn (Book $record): string => trim($record->title.' — '.$record->author, ' —'))
                            ->searchable(['title', 'author'])
                            ->required(fn (Get $get): bool => $get('link_type') === 'book')
                            ->visible(fn (Get $get): bool => $get('link_type') === 'book'),
                        Select::make('category_id')
                            ->label('دسته‌بندی')
                            ->relationship('category', 'name')
                            ->searchable()
                            ->preload()
                            ->required(fn (Get $get): bool => $get('link_type') === 'category')
                            ->visible(fn (Get $get): bool => $get('link_type') === 'category'),
                    ]),

                Section::make('روش ارسال')
                    ->icon(Heroicon::OutlinedPaperAirplane)
                    ->schema([
                        Toggle::make('send_push')
                            ->label('اعلان اپ')
                            ->default(true)
                            ->live()
                            ->helperText('اعلان روی گوشی (اپ اندروید و وب‌اپ آیفون) برای کسانی که اعلان را روشن کرده‌اند، و پیام در صندوق اعلان‌های اپ برای همه مخاطبان. رایگان.')
                            ->rule(fn (Get $get): Closure => function (string $attribute, $value, Closure $fail) use ($get) {
                                if (! $value && ! $get('send_sms')) {
                                    $fail('دست‌کم یکی از «اعلان اپ» یا «پیامک» را انتخاب کنید.');
                                }
                            }),
                        Toggle::make('send_sms')
                            ->label('پیامک')
                            ->default(false)
                            ->live()
                            ->helperText(fn (): string => 'از خط تبلیغاتی '.(config('hyperketab.campaigns.sms_from') ? Fa::digits((string) config('hyperketab.campaigns.sms_from')) : '(تنظیم نشده)')
                                .'، فقط به مشتریانی که شماره موبایل دارند. هزینه دارد؛ حداکثر '.Fa::number((int) config('hyperketab.campaigns.sms_max')).' شماره در هر ارسال.'),
                        Textarea::make('sms_text')
                            ->label('متن پیامک')
                            ->required(fn (Get $get): bool => (bool) $get('send_sms'))
                            ->visible(fn (Get $get): bool => (bool) $get('send_sms'))
                            ->maxLength(600)
                            ->rows(4)
                            ->live(onBlur: true)
                            ->placeholder('مثلاً: هایپر کتاب: ۳۰٪ تخفیف کتاب‌های صوتی تا جمعه. hyperketab.com')
                            ->helperText(fn (Get $get): string => self::smsLength((string) $get('sms_text'))
                                .' پیامک لینک اپ را باز نمی‌کند؛ نشانی سایت را در متن بنویسید. اگر پنل «لغو۱۱» را خودکار اضافه نمی‌کند، آن را آخر متن بنویسید.'),
                    ]),

                Section::make('مخاطبان')
                    ->icon(Heroicon::OutlinedUserGroup)
                    ->columns(2)
                    ->schema([
                        Select::make('segment')
                            ->label('گروه')
                            ->options(Audience::SEGMENTS)
                            ->default('all')
                            ->required()
                            ->native(false)
                            ->live(),
                        Select::make('segment_params.book_id')
                            ->label('کتاب')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Book::query()->where('title', 'like', "%{$search}%")->orderBy('title')->limit(50)->pluck('title', 'id')->all())
                            ->getOptionLabelUsing(fn ($value): ?string => Book::query()->whereKey($value)->value('title'))
                            ->required(fn (Get $get): bool => $get('segment') === 'book_buyers')
                            ->visible(fn (Get $get): bool => $get('segment') === 'book_buyers')
                            ->live()
                            ->helperText('هر کسی که نسخه‌ای از این کتاب را در اپ خریده است.'),
                        Select::make('segment_params.category_id')
                            ->label('دسته‌بندی')
                            ->options(fn (): array => Category::query()->orderBy('sort')->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->required(fn (Get $get): bool => $get('segment') === 'category_buyers')
                            ->visible(fn (Get $get): bool => $get('segment') === 'category_buyers')
                            ->live(),
                        TextInput::make('segment_params.hours')
                            ->label('سبد دست‌نخورده از')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->maxValue(720)
                            ->default(24)
                            ->suffix('ساعت پیش')
                            ->required(fn (Get $get): bool => $get('segment') === 'cart')
                            ->visible(fn (Get $get): bool => $get('segment') === 'cart')
                            ->live(onBlur: true)
                            ->helperText('مشتریانی که در اپ وارد شده‌اند و کتابی در سبد دارند ولی هنوز نخریده‌اند. از نسخه جدید اپ به بعد ثبت می‌شود.'),
                        TextInput::make('segment_params.days')
                            ->label('به اپ سر نزده‌اند از')
                            ->numeric()
                            ->integer()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->default(30)
                            ->suffix('روز پیش')
                            ->required(fn (Get $get): bool => $get('segment') === 'inactive')
                            ->visible(fn (Get $get): bool => $get('segment') === 'inactive')
                            ->live(onBlur: true),
                        Select::make('segment_params.customer_id')
                            ->label('مشتری')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => self::customerOptions($search))
                            ->getOptionLabelUsing(fn ($value): string => Audience::customerLabel((int) $value))
                            ->required(fn (Get $get): bool => $get('segment') === 'customer')
                            ->visible(fn (Get $get): bool => $get('segment') === 'customer')
                            ->live()
                            ->helperText('نام یا شماره موبایل را جستجو کنید.'),
                        TextEntry::make('audience_preview')
                            ->label('تعداد مخاطبان (همین حالا)')
                            ->state(fn (Get $get): string => self::preview($get))
                            ->weight(FontWeight::SemiBold)
                            ->columnSpanFull(),
                    ]),

                Section::make('زمان ارسال')
                    ->icon(Heroicon::OutlinedClock)
                    ->schema([
                        DateTimePicker::make('scheduled_at')
                            ->label('زمان ارسال')
                            ->seconds(false)
                            ->timezone(Fa::TIMEZONE)
                            ->helperText(fn (): string => 'به وقت تهران. خالی = همان لحظه‌ای که «ارسال» را بزنید. پیامک‌ها فقط بین ساعت '
                                .Fa::digits(BulkSms::hours()[0]).' تا '.Fa::digits(BulkSms::hours()[1]).' ارسال می‌شوند و اگر زودتر باشد تا آن ساعت صبر می‌کنند.'),
                    ]),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                Section::make('پیام')
                    ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                    ->columnSpan(['lg' => 2])
                    ->columns(2)
                    ->schema([
                        TextEntry::make('title')->label('عنوان')->weight(FontWeight::SemiBold)->columnSpanFull(),
                        TextEntry::make('body')->label('متن')->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-wrap']),
                        TextEntry::make('link')->label('لمس اعلان')->state(fn (Campaign $record): string => self::describeLink($record)),
                        TextEntry::make('channels')->label('روش ارسال')->state(fn (Campaign $record): array => self::channels($record))->badge()->color('gray'),
                        TextEntry::make('sms_text')->label('متن پیامک')->visible(fn (Campaign $record): bool => $record->send_sms)
                            ->helperText(fn (Campaign $record): string => self::smsLength((string) $record->sms_text))
                            ->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-wrap']),
                        TextEntry::make('segment')->label('مخاطبان')->state(fn (Campaign $record): string => Audience::describe($record->segment, $record->segment_params))->columnSpanFull(),
                    ]),
                Section::make('وضعیت')
                    ->icon(Heroicon::OutlinedSignal)
                    ->columnSpan(['lg' => 1])
                    ->schema([
                        TextEntry::make('status')->label('وضعیت')->badge()
                            ->formatStateUsing(fn (string $state): string => Campaign::STATUSES[$state] ?? $state)
                            ->color(fn (string $state): string => Campaign::STATUS_COLORS[$state] ?? 'gray'),
                        TextEntry::make('note')->label('توضیح')->placeholder('—')->color('warning')->visible(fn (Campaign $record): bool => filled($record->note)),
                        TextEntry::make('scheduled_at')->label('زمان ارسال')
                            ->formatStateUsing(fn ($state): string => Fa::dateTime($state))->placeholder('با زدن «ارسال»'),
                        Columns::dateTimeEntry('started_at', 'شروع ارسال')->visible(fn (Campaign $record): bool => $record->started_at !== null),
                        Columns::dateTimeEntry('finished_at', 'پایان')->visible(fn (Campaign $record): bool => $record->finished_at !== null),
                        TextEntry::make('author.name')->label('نویسنده')->placeholder('—'),
                    ]),
                Section::make('نتیجه')
                    ->icon(Heroicon::OutlinedChartBar)
                    ->columnSpanFull()
                    ->columns(4)
                    ->visible(fn (Campaign $record): bool => in_array($record->status, ['sending', 'sent', 'cancelled', 'failed'], true) && $record->started_at !== null)
                    ->schema([
                        TextEntry::make('recipients')->label('مخاطبان')->formatStateUsing(fn ($state): string => Fa::number($state)),
                        TextEntry::make('push_result')->label('اعلان روی گوشی')->visible(fn (Campaign $record): bool => $record->send_push)
                            ->state(fn (Campaign $record): string => Fa::number($record->push_sent).' رسید · '.Fa::number($record->push_failed).' ناموفق')
                            ->helperText(fn (Campaign $record): string => Fa::number($record->push_none).' نفر اعلان روشنی نداشتند و فقط در صندوق اعلان‌ها می‌بینند.'),
                        TextEntry::make('push_opened')->label('باز شده')->visible(fn (Campaign $record): bool => $record->send_push)
                            ->formatStateUsing(fn ($state, Campaign $record): string => Fa::number($state).($record->recipients ? ' ('.Fa::digits((string) round(100 * $state / $record->recipients)).'٪ مخاطبان)' : '')),
                        TextEntry::make('sms_result')->label('پیامک')->visible(fn (Campaign $record): bool => $record->send_sms)
                            ->state(fn (Campaign $record): string => Fa::number($record->sms_sent).' ارسال · '.Fa::number($record->sms_failed).' ناموفق')
                            ->helperText(fn (Campaign $record): string => Fa::number($record->sms_skipped).' نفر شماره نداشتند یا شماره‌شان تکراری بود · حدود '
                                .Fa::number($record->sms_sent * BulkSms::parts((string) $record->sms_text)).' پیامک مصرف شد.'),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['book:id,title', 'category:id,name']))
            ->defaultSort('id', 'desc')
            ->poll('15s')
            ->emptyStateHeading('هنوز پیامی ساخته نشده')
            ->emptyStateDescription('با «پیام گروهی جدید» یک اعلان یا پیامک برای گروهی از مشتریان بنویسید.')
            ->columns([
                TextColumn::make('title')
                    ->label('پیام')
                    ->weight(FontWeight::SemiBold)
                    ->description(fn (Campaign $record): string => str($record->body)->limit(70)->toString())
                    ->searchable(['title', 'body'])
                    ->wrap(),
                TextColumn::make('segment')
                    ->label('مخاطبان')
                    ->state(fn (Campaign $record): string => Audience::describe($record->segment, $record->segment_params))
                    ->wrap(),
                TextColumn::make('channels')
                    ->label('روش')
                    ->state(fn (Campaign $record): array => self::channels($record))
                    ->badge()
                    ->color('gray'),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => Campaign::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => Campaign::STATUS_COLORS[$state] ?? 'gray')
                    ->description(fn (Campaign $record): ?string => $record->status === 'scheduled' && $record->scheduled_at ? Fa::dateTime($record->scheduled_at) : null),
                TextColumn::make('result')
                    ->label('نتیجه')
                    ->state(fn (Campaign $record): ?string => $record->started_at ? self::shortResult($record) : null)
                    ->placeholder('—')
                    ->wrap(),
                Columns::dateTime('started_at', 'ارسال')->toggleable(),
                Columns::dateTime('created_at', 'ساخت')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options(Campaign::STATUSES),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [RecipientsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCampaigns::route('/'),
            'create' => CreateCampaign::route('/create'),
            'view' => ViewCampaign::route('/{record}'),
            'edit' => EditCampaign::route('/{record}/edit'),
        ];
    }

    /** @return list<string> */
    public static function channels(Campaign $c): array
    {
        return array_values(array_filter([$c->send_push ? 'اعلان اپ' : null, $c->send_sms ? 'پیامک' : null]));
    }

    public static function describeLink(Campaign $c): string
    {
        return match ($c->link_type) {
            'book' => $c->book ? 'کتاب «'.$c->book->title.'»' : 'کتاب حذف شده (اپ باز می‌شود)',
            'category' => $c->category ? 'دسته «'.$c->category->name.'»' : 'دسته حذف شده (اپ باز می‌شود)',
            default => 'فقط باز شدن اپ',
        };
    }

    public static function shortResult(Campaign $c): string
    {
        return implode(' · ', array_filter([
            Fa::number($c->recipients).' نفر',
            $c->send_push ? 'اعلان '.Fa::number($c->push_sent).' · باز '.Fa::number($c->push_opened) : null,
            $c->send_sms ? 'پیامک '.Fa::number($c->sms_sent).($c->sms_failed ? ' (ناموفق '.Fa::number($c->sms_failed).')' : '') : null,
        ]));
    }

    public static function smsLength(string $text): string
    {
        $len = mb_strlen($text);

        return $len ? Fa::number($len).' نویسه = '.Fa::number(BulkSms::parts($text)).' پیامک برای هر نفر.' : '';
    }

    /** the live audience line of the form */
    public static function preview(Get $get): string
    {
        $segment = (string) $get('segment');
        if (! isset(Audience::SEGMENTS[$segment])) {
            return '—';
        }
        $s = app(Audience::class)->summary($segment, array_filter((array) $get('segment_params'), fn ($v) => $v !== null && $v !== ''));
        $parts = [Fa::number($s['customers']).' مشتری'];
        if ($get('send_push')) {
            $parts[] = Fa::number($s['push']).' نفر با اعلان روشن';
        }
        if ($get('send_sms')) {
            $sms = $s['phones'] * max(1, BulkSms::parts((string) $get('sms_text')));
            $parts[] = Fa::number($s['phones']).' شماره موبایل ≈ '.Fa::number($sms).' پیامک';
            if ($s['phones'] > (int) config('hyperketab.campaigns.sms_max')) {
                $parts[] = 'بیشتر از سقف '.Fa::number((int) config('hyperketab.campaigns.sms_max')).' شماره؛ ارسال انجام نمی‌شود';
            }
        }

        return implode(' · ', $parts);
    }

    /** @return array<int, string> */
    public static function customerOptions(string $search): array
    {
        return Customer::query()
            ->where(fn (Builder $q) => $q->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', '%'.Digits::latin($search).'%'))
            ->orderByDesc('last_login_at')->limit(30)->get(['id', 'name', 'phone'])
            ->mapWithKeys(fn (Customer $c) => [$c->id => trim(($c->name ?: 'بی‌نام').' · '.Fa::digits((string) $c->phone), ' ·')])
            ->all();
    }
}
