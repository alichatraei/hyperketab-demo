<?php

namespace App\Filament\Admin\Pages;

use App\Filament\Admin\Concerns\SuperAdminOnly;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\ShippingMethod;
use App\Services\ShippingCalculator;
use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * «پیش‌نمایش محاسبه»: try a sample print cart against the current packaging tiers, shipping methods and
 * free-shipping offers — exactly what the app gets from ShippingCalculator::quote().
 */
class ShippingPreview extends Page
{
    use SuperAdminOnly;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static string|UnitEnum|null $navigationGroup = Nav::SHIPPING;

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'پیش‌نمایش محاسبه';

    protected static ?string $title = 'پیش‌نمایش محاسبه هزینه ارسال';

    protected static ?string $slug = 'shipping-preview';

    /** @var array<string, mixed> */
    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill(['amount' => 250000, 'count' => 2, 'method' => null, 'city' => 'تهران']);
    }

    public function getSubheading(): ?string
    {
        return 'یک سبد خرید نمونه بسازید و ببینید اپ چه هزینه‌ای برای چاپ و بسته‌بندی و ارسال نشان می‌دهد.';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(['lg' => 2])
            ->components([
                Section::make('سبد خرید نمونه')
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->description('فقط کتاب‌های چاپی در این محاسبه اثر دارند.')
                    ->columns(2)
                    ->schema([
                        TextInput::make('amount')
                            ->label('مبلغ کتاب‌های چاپی')
                            ->suffix('تومان')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->live(debounce: 400),
                        TextInput::make('count')
                            ->label('تعداد کتاب چاپی')
                            ->numeric()
                            ->integer()
                            ->minValue(0)
                            ->live(debounce: 400),
                        Select::make('method')
                            ->label('روش ارسال')
                            ->options(fn () => ShippingMethod::query()->where('is_active', true)->orderBy('sort')->pluck('title', 'key')->all())
                            ->placeholder('اولین روش مجاز')
                            ->live(),
                        TextInput::make('city')
                            ->label('شهر مقصد')
                            ->placeholder('مثلاً تهران')
                            ->live(debounce: 400),
                    ]),

                Section::make('نتیجه')
                    ->icon(Heroicon::OutlinedCalculator)
                    ->inlineLabel()
                    ->schema([
                        TextEntry::make('r_packaging')
                            ->label('چاپ و بسته‌بندی')
                            ->state(fn (): string => $this->money($this->quote()['packaging'])),
                        TextEntry::make('r_shipping')
                            ->label('ارسال')
                            ->state(fn (): string => $this->money($this->quote()['shipping']))
                            ->helperText(fn (): ?string => $this->methodLine()),
                        TextEntry::make('r_total')
                            ->label('جمع')
                            ->state(fn (): string => $this->money($this->quote()['total']))
                            ->weight(FontWeight::Bold)
                            ->size(TextSize::Large)
                            ->color('primary'),
                        TextEntry::make('r_offer')
                            ->label('ارسال رایگان')
                            ->state(fn (): string => $this->quote()['offer']['message'] ?: 'پیشنهاد ارسال رایگان فعالی وجود ندارد.')
                            ->badge(fn (): bool => $this->quote()['offer']['unlocked'])
                            ->color(fn (): string => match (true) {
                                $this->quote()['offer']['unlocked'] => 'success',
                                $this->quote()['offer']['available'] => 'warning',
                                default => 'gray',
                            }),
                        TextEntry::make('r_progress')
                            ->label('پیشرفت تا ارسال رایگان')
                            ->state(fn (): string => Fa::digits($this->quote()['offer']['progress']).'٪ — اپ بنر «بازگشت و خرید بیشتر» را نشان می‌دهد.')
                            ->visible(fn (): bool => $this->quote()['offer']['available'] && ! $this->quote()['offer']['unlocked']),
                        TextEntry::make('r_methods')
                            ->label('روش‌های مجاز این شهر')
                            ->state(fn (): array => $this->methods())
                            ->badge()
                            ->color('gray')
                            ->placeholder('هیچ روش ارسالی برای این شهر فعال نیست.'),
                    ]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedSchema::make('form'),
        ]);
    }

    /** @var array{0:string, 1:array}|null memo for one render */
    protected ?array $quoteMemo = null;

    /** @return array{packaging:int, shipping:int, total:int, method:?string, free:bool, offer:array} */
    public function quote(): array
    {
        $data = $this->data ?? [];
        $args = [
            max(0, (int) ($data['amount'] ?? 0)),
            max(0, (int) ($data['count'] ?? 0)),
            filled($data['method'] ?? null) ? (string) $data['method'] : null,
            filled($data['city'] ?? null) ? trim((string) $data['city']) : null,
        ];
        $key = serialize($args);
        if ($this->quoteMemo === null || $this->quoteMemo[0] !== $key) {
            $this->quoteMemo = [$key, app(ShippingCalculator::class)->quote(...$args)];
        }

        return $this->quoteMemo[1];
    }

    /** @return list<string> */
    protected function methods(): array
    {
        $city = $this->data['city'] ?? null;

        return app(ShippingCalculator::class)->methodsFor(filled($city) ? (string) $city : null)->pluck('title')->all();
    }

    protected function methodLine(): ?string
    {
        $quote = $this->quote();
        if ($quote['free']) {
            return 'شرط ارسال رایگان برقرار است.';
        }
        if (! $quote['method']) {
            return ((int) ($this->data['count'] ?? 0)) > 0 ? 'روش ارسالی برای این شهر پیدا نشد.' : null;
        }
        $title = ShippingMethod::query()->where('key', $quote['method'])->value('title');
        $asked = $this->data['method'] ?? null;

        return 'با '.$title.(filled($asked) && $asked !== $quote['method'] ? ' (روش انتخابی برای این شهر مجاز نیست)' : '');
    }

    protected function money(int $amount): string
    {
        return $this->quote()['free'] ? 'رایگان' : Fa::toman($amount);
    }
}
