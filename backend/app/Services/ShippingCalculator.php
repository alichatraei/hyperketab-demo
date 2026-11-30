<?php

namespace App\Services;

use App\Models\PackagingTier;
use App\Models\ShippingMethod;
use App\Models\ShippingOffer;
use Illuminate\Support\Collection;

/**
 * Printing/packaging + shipping cost for print books, and the free-shipping offers.
 *
 *  - packaging: tier by number of printed books (min..max → cost; the open-ended tier adds per_extra per book above min)
 *  - shipping:  method cost + per_extra for each book after the first; a method may be limited to some cities
 *  - offers:    amount (print subtotal ≥ threshold) or count (printed books ≥ threshold);
 *               when any live offer is met, packaging AND shipping are 0
 *
 * Mirrors src/data/shipping.ts in the app — keep the two in sync (tests/Unit/ShippingCalculatorTest.php).
 */
class ShippingCalculator
{
    /** Rules in the JSON shape the app expects (GET /api/v1/shipping/rules). */
    public function rules(): array
    {
        return [
            'packaging' => PackagingTier::orderBy('min_qty')->get()->map(fn ($t) => array_filter([
                'min' => $t->min_qty, 'max' => $t->max_qty, 'cost' => $t->cost, 'perExtra' => $t->per_extra ?: null,
            ], fn ($v, $k) => $v !== null || $k === 'max', ARRAY_FILTER_USE_BOTH))->values()->all(),
            'methods' => ShippingMethod::where('is_active', true)->orderBy('sort')->get()->map(fn ($m) => array_filter([
                'key' => $m->key, 'title' => $m->title, 'eta' => $m->eta ?? '', 'cost' => $m->cost,
                'perExtra' => $m->per_extra ?: null, 'cities' => $m->cities ?: null,
            ], fn ($v) => $v !== null))->values()->all(),
            'offers' => ShippingOffer::live()->get()->map(fn ($o) => [
                'type' => $o->type, 'threshold' => $o->threshold, 'active' => true,
            ])->values()->all(),
            'offerNote' => ShippingOffer::live()->whereNotNull('note')->value('note'),
        ];
    }

    public function packagingCost(int $count): int
    {
        if ($count <= 0) {
            return 0;
        }
        $tiers = PackagingTier::orderBy('min_qty')->get();
        $tier = $tiers->first(fn ($t) => $count >= $t->min_qty && ($t->max_qty === null || $count <= $t->max_qty)) ?? $tiers->last();
        if (! $tier) {
            return 0;
        }

        return $tier->cost + ($tier->per_extra && $count > $tier->min_qty ? ($count - $tier->min_qty) * $tier->per_extra : 0);
    }

    /** @return Collection<int, ShippingMethod> methods available for the destination city */
    public function methodsFor(?string $city): Collection
    {
        return ShippingMethod::where('is_active', true)->orderBy('sort')->get()
            ->filter(fn ($m) => empty($m->cities) || ($city !== null && in_array(trim($city), $m->cities, true)))
            ->values();
    }

    /**
     * Offer status for a cart: available / unlocked / what is still missing / progress (0–100) / message.
     */
    public function offerStatus(int $printAmount, int $printCount): array
    {
        $offers = ShippingOffer::live()->where('threshold', '>', 0)->get();
        if ($offers->isEmpty()) {
            return ['available' => false, 'unlocked' => false, 'progress' => 0, 'message' => ''];
        }
        $value = fn ($o) => $o->type === 'amount' ? $printAmount : $printCount;
        if ($offers->first(fn ($o) => $value($o) >= $o->threshold)) {
            return ['available' => true, 'unlocked' => true, 'progress' => 100, 'message' => 'ارسال و بسته‌بندی این سفارش رایگان است.'];
        }
        $best = $offers->map(fn ($o) => $value($o) / $o->threshold * 100)->max();
        $amount = $offers->firstWhere('type', 'amount');
        $count = $offers->firstWhere('type', 'count');
        $remainingAmount = $amount ? max(0, $amount->threshold - $printAmount) : null;
        $remainingCount = $count ? max(0, $count->threshold - $printCount) : null;
        $parts = array_values(array_filter([
            $remainingAmount !== null ? self::fa(number_format($remainingAmount, 0, '', '٬')).' تومان کتاب چاپی دیگر' : null,
            $remainingCount !== null ? self::fa((string) $remainingCount).' کتاب چاپی دیگر' : null,
        ]));
        $note = $offers->whereNotNull('note')->first()?->note;

        return [
            'available' => true,
            'unlocked' => false,
            'remainingAmount' => $remainingAmount,
            'remainingCount' => $remainingCount,
            'progress' => (int) min(99, round($best)),
            'message' => 'با خرید '.implode(' یا ', $parts).'، ارسال و بسته‌بندی رایگان می‌شود.'.($note ? ' '.$note : ''),
        ];
    }

    /**
     * @return array{packaging:int, shipping:int, total:int, method:?string, free:bool, offer:array}
     */
    public function quote(int $printAmount, int $printCount, ?string $methodKey = null, ?string $city = null): array
    {
        $offer = $this->offerStatus($printAmount, $printCount);
        if ($printCount <= 0) {
            return ['packaging' => 0, 'shipping' => 0, 'total' => 0, 'method' => null, 'free' => false, 'offer' => $offer];
        }
        $methods = $this->methodsFor($city);
        $method = $methods->firstWhere('key', $methodKey) ?? $methods->first();
        $free = $offer['unlocked'];
        $packaging = $free ? 0 : $this->packagingCost($printCount);
        $shipping = ($free || ! $method) ? 0 : $method->cost + ($method->per_extra && $printCount > 1 ? ($printCount - 1) * $method->per_extra : 0);

        return ['packaging' => $packaging, 'shipping' => $shipping, 'total' => $packaging + $shipping, 'method' => $method?->key, 'free' => $free, 'offer' => $offer];
    }

    private static function fa(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }
}
