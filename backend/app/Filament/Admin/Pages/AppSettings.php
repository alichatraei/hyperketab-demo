<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Support\Nav;
use App\Support\Digits;
use App\Support\Settings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * «تنظیمات اپ»: support contacts, FAQ and feature switches the app reads from GET /api/v1/app/config.
 * Stored with App\Support\Settings; saving clears its cache so the app sees the change at once (plus up to
 * 5 minutes of HTTP caching on the device).
 */
class AppSettings extends Page
{
    use SuperAdminOnly;

    /** form field → settings key */
    private const FIELDS = [
        'phone' => 'support.phone',
        'email' => 'support.email',
        'hours' => 'support.hours',
        'telegram' => 'support.telegram',
        'whatsapp' => 'support.whatsapp',
        'faq' => 'faq',
        'invite_enabled' => 'invite.enabled',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = Nav::SYSTEM;

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'تنظیمات اپ';

    protected static ?string $title = 'تنظیمات اپ';

    protected static ?string $slug = 'app-settings';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $values = [];
        foreach (self::FIELDS as $field => $key) {
            $values[$field] = Settings::get($key);
        }
        $values['faq'] = array_values(array_filter((array) ($values['faq'] ?? []), 'is_array'));
        $values['invite_enabled'] = (bool) $values['invite_enabled'];
        $this->form->fill($values);
    }

    public function getSubheading(): ?string
    {
        return 'اطلاعات تماس پشتیبانی و پرسش‌های پرتکرار که در اپ نمایش داده می‌شوند. راه‌های تماسی که خالی بمانند در اپ نمایش داده نمی‌شوند؛ اگر پرسشی وارد نشود، اپ پرسش‌های پیش‌فرض خودش را نشان می‌دهد.';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('پشتیبانی')
                    ->icon(Heroicon::OutlinedLifebuoy)
                    ->columns(2)
                    ->schema([
                        TextInput::make('phone')
                            ->label('تلفن پشتیبانی')
                            ->tel()
                            ->telRegex('/^\s*\+?[\d۰-۹٠-٩\s\-().\/]{3,30}$/u')
                            ->maxLength(30)
                            ->placeholder('021-12345678'),
                        TextInput::make('email')
                            ->label('ایمیل پشتیبانی')
                            ->email()
                            ->maxLength(150),
                        TextInput::make('hours')
                            ->label('ساعات پاسخگویی')
                            ->maxLength(120)
                            ->placeholder('شنبه تا پنجشنبه ۹ تا ۱۸')
                            ->columnSpanFull(),
                        TextInput::make('telegram')
                            ->label('تلگرام')
                            ->url()
                            ->startsWith(['https://'])
                            ->maxLength(200)
                            ->placeholder('https://t.me/hyperketab')
                            ->helperText('لینک کامل؛ خالی = در اپ نمایش داده نمی‌شود.'),
                        TextInput::make('whatsapp')
                            ->label('واتساپ')
                            ->url()
                            ->startsWith(['https://'])
                            ->maxLength(200)
                            ->placeholder('https://wa.me/989121234567')
                            ->helperText('لینک کامل؛ خالی = در اپ نمایش داده نمی‌شود.'),
                    ]),

                Section::make('پرسش‌های پرتکرار')
                    ->icon(Heroicon::OutlinedQuestionMarkCircle)
                    ->description('اگر خالی بماند، اپ پرسش‌های پیش‌فرض خودش را نشان می‌دهد.')
                    ->schema([
                        Repeater::make('faq')
                            ->label('پرسش‌ها')   // still read by screen readers
                            ->hiddenLabel()
                            ->schema([
                                TextInput::make('q')->label('پرسش')->required()->maxLength(200),
                                Textarea::make('a')->label('پاسخ')->required()->rows(3)->maxLength(2000),
                            ])
                            ->addActionLabel('افزودن پرسش')
                            ->reorderable()
                            ->collapsible()
                            ->itemLabel(fn (array $state): ?string => $state['q'] ?? null)
                            ->defaultItems(0),
                    ]),

                Section::make('برنامه دعوت از دوستان')
                    ->icon(Heroicon::OutlinedGift)
                    ->schema([
                        Toggle::make('invite_enabled')
                            ->label('نمایش برنامه دعوت در اپ')
                            ->helperText('فعلاً منطق دعوت و پاداش در بک‌اند پیاده‌سازی نشده است؛ این گزینه فقط ذخیره می‌شود. تا آماده شدن آن خاموش بماند.'),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')->label('ذخیره')->submit('save')->keyBindings(['mod+s']),
                    ])->key('form-actions'),
                ]),
        ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();
        $values = [];
        foreach (self::FIELDS as $field => $key) {
            $value = $data[$field] ?? null;
            $values[$key] = is_string($value) ? (trim($value) !== '' ? trim($value) : null) : $value;
        }
        if ($values['support.phone'] !== null) {
            $values['support.phone'] = Digits::latin($values['support.phone']); // the app dials it (tel:)
        }
        $values['faq'] = collect($data['faq'] ?? [])
            ->map(fn (array $item): array => ['q' => trim((string) ($item['q'] ?? '')), 'a' => trim((string) ($item['a'] ?? ''))])
            ->filter(fn (array $item): bool => $item['q'] !== '' && $item['a'] !== '')
            ->values()->all();
        $values['invite.enabled'] = (bool) ($data['invite_enabled'] ?? false);

        Settings::setMany($values); // also clears the settings cache

        Notification::make()->success()->title('تنظیمات اپ ذخیره شد')->send();
    }
}
