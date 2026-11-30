<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Models\Order;
use App\Services\WooCommerce\Client as WooCommerce;
use App\Services\WordPress\CouponUsage;
use App\Support\Digits;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Discount codes are WooCommerce coupons on the website. They are mapped to the app's Coupon type
 * {code,title,percent?,amount?,max?,min?,maxSpend?,excludeSale?,format?,expires} and applied with the same rules as
 * the app's couponDiscount() (src/api/index.ts). Optional custom fields on the coupon:
 *   hk_format = ebook|audio|print  (only that format counts)   hk_max = cap in toman (percent coupons)
 *
 * Only what the app can apply faithfully is accepted: «percent» and «fixed_cart» coupons without product/category
 * restrictions or an item-count limit. Anything else is refused («only on the website»), never applied loosely.
 */
class CouponService
{
    /** Pending (unpaid) app orders hold a use of their coupon this long — they may still be paid. */
    public const PENDING_HOLD_MINUTES = 30;

    public const WEBSITE_ONLY = 'این کد تخفیف فقط در سایت هایپر کتاب قابل استفاده است.';

    public function __construct(private readonly WooCommerce $woo, private readonly CouponUsage $usage) {}

    /** The code as orders store it (upper case, Latin digits, trimmed). */
    public static function normalize(string $code): string
    {
        return Str::upper(trim(Digits::latin($code)));
    }

    /**
     * Validates the code like WooCommerce (usage limit, per-user limit, e-mail restrictions) and maps it. App orders
     * count as uses when paid but not yet counted on the website, and while pending for PENDING_HOLD_MINUTES.
     *
     * @return array{code:string,title:string,percent?:float,amount?:int,max?:int,min?:int,maxSpend?:int,excludeSale?:bool,format?:string,expires:int}
     */
    public function find(string $code, ?Customer $customer = null): array
    {
        $code = self::normalize($code);
        if ($code === '') {
            throw new ApiException('کد تخفیف را وارد کنید.');
        }
        $wc = $this->woo->findCoupon($code);
        if (! $wc) {
            throw new ApiException('کد تخفیف معتبر نیست.');
        }
        $type = (string) ($wc['discount_type'] ?? 'fixed_cart');
        if (! in_array($type, ['percent', 'fixed_cart'], true) || $this->hasUnsupportedRestriction($wc)) {
            throw new ApiException(self::WEBSITE_ONLY);
        }
        $limit = (int) ($wc['usage_limit'] ?? 0);
        if ($limit > 0 && (int) ($wc['usage_count'] ?? 0) + $this->appUses($code)->count() >= $limit) {
            throw new ApiException('ظرفیت استفاده از این کد تخفیف تمام شده است.');
        }
        $perUser = (int) ($wc['usage_limit_per_user'] ?? 0);
        if ($perUser > 0 && $customer && $this->usesBy($code, $wc, $customer) + $this->appUses($code)->where('customer_id', $customer->id)->count() >= $perUser) {
            throw new ApiException($perUser === 1 ? 'شما قبلاً از این کد تخفیف استفاده کرده‌اید.' : 'سقف استفاده شما از این کد تخفیف پر شده است.');
        }
        $emails = array_map('strtolower', (array) ($wc['email_restrictions'] ?? []));
        if ($emails && ! in_array(strtolower((string) $customer?->email), $emails, true)) {
            throw new ApiException('این کد تخفیف برای حساب شما نیست.');
        }

        $meta = collect($wc['meta_data'] ?? [])->mapWithKeys(fn ($m) => [ltrim((string) ($m['key'] ?? ''), '_') => $m['value'] ?? null]);
        $value = (float) ($wc['amount'] ?? 0);
        $expires = ! empty($wc['date_expires_gmt']) ? Carbon::parse($wc['date_expires_gmt'], 'UTC')
            : (! empty($wc['date_expires']) ? Carbon::parse($wc['date_expires'], config('hyperketab.wordpress.timezone')) : null);
        $format = in_array($meta['hk_format'] ?? null, ['ebook', 'audio', 'print'], true) ? $meta['hk_format'] : null;

        $coupon = ['code' => $code];
        if ($type === 'percent') {
            $coupon['percent'] = $value == (int) $value ? (int) $value : $value;
            $coupon['title'] = trim((string) ($wc['description'] ?? '')) ?: Digits::persian((string) $coupon['percent']).'٪ تخفیف';
        } else {
            $coupon['amount'] = (int) round($value);
            $coupon['title'] = trim((string) ($wc['description'] ?? '')) ?: Digits::persian(number_format((int) $value, 0, '', '٬')).' تومان تخفیف';
        }
        if (! empty($meta['hk_max']) && (int) $meta['hk_max'] > 0) {
            $coupon['max'] = (int) $meta['hk_max'];
        }
        if ((float) ($wc['minimum_amount'] ?? 0) > 0) {
            $coupon['min'] = (int) round((float) $wc['minimum_amount']);
        }
        if ((float) ($wc['maximum_amount'] ?? 0) > 0) {
            $coupon['maxSpend'] = (int) round((float) $wc['maximum_amount']);
        }
        if (filter_var($wc['exclude_sale_items'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $coupon['excludeSale'] = true;
        }
        if ($format) {
            $coupon['format'] = $format;
        }
        // the app compares with Date.now(): ms; no expiry → one year ahead
        $coupon['expires'] = ($expires ?? now()->addYear())->getTimestampMs();

        return $coupon;
    }

    /** WooCommerce restrictions the app cannot apply (products, categories, item-count limit). */
    private function hasUnsupportedRestriction(array $wc): bool
    {
        foreach (['product_ids', 'excluded_product_ids', 'product_categories', 'excluded_product_categories'] as $key) {
            if (array_filter((array) ($wc[$key] ?? []))) {
                return true;
            }
        }

        // "limit usage to X items" only changes percent coupons (WooCommerce ignores it for fixed_cart)
        return ($wc['discount_type'] ?? '') === 'percent' && (int) ($wc['limit_usage_to_x_items'] ?? 0) > 0;
    }

    /**
     * App orders with this code that use it but are not in the website's counters (yet): paid and not recorded on
     * the website (recording failed, retried by hk:push-woo-orders), or pending for less than PENDING_HOLD_MINUTES.
     */
    private function appUses(string $code): Builder
    {
        return Order::query()->where('coupon', $code)->where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->whereNotNull('paid_at')->whereNull('coupon_recorded_at'))
            ->orWhere(fn (Builder $q) => $q->whereNull('paid_at')->where('status', 'pending')
                ->where('created_at', '>=', now()->subMinutes(self::PENDING_HOLD_MINUTES))));
    }

    /** `_used_by` rows of this customer on the website (as WooCommerce counts them); REST `used_by` if the DB is unreachable. */
    private function usesBy(string $code, array $wc, Customer $customer): int
    {
        try {
            $id = $this->usage->couponId($code);

            return $id ? $this->usage->usesBy($id, $customer->wp_user_id ? (int) $customer->wp_user_id : null, $customer->email) : 0;
        } catch (Throwable $e) {
            Log::warning('Coupon per-user usage lookup on the website DB failed', ['coupon' => $code, 'error' => $e->getMessage()]);
            $mine = CouponUsage::usedByValues($customer->wp_user_id ? (int) $customer->wp_user_id : null, $customer->email);

            return collect((array) ($wc['used_by'] ?? []))->filter(fn ($v) => in_array(mb_strtolower(trim((string) $v)), $mine, true))->count();
        }
    }

    /**
     * Same as the app's couponDiscount(). Throws ApiException when the coupon does not apply.
     *
     * base = the lines the coupon applies to: its format only (hk_format), and without discounted lines (an old /
     * strike price, `sale`) when the coupon excludes sale items. The discount never exceeds that base, so a fixed
     * coupon for one format cannot take money off the other formats.
     *
     * @param  list<array{format:string, amount:int, sale?:bool}>  $lines
     */
    public function discount(array $coupon, array $lines): int
    {
        $all = array_sum(array_map(fn ($l) => (int) $l['amount'], $lines));
        $inFormat = array_filter($lines, fn ($l) => empty($coupon['format']) || $l['format'] === $coupon['format']);
        $eligible = empty($coupon['excludeSale']) ? $inFormat : array_filter($inFormat, fn ($l) => empty($l['sale']));
        $base = array_sum(array_map(fn ($l) => (int) $l['amount'], $eligible));
        if ($coupon['expires'] < now()->getTimestampMs()) {
            throw new ApiException('مهلت استفاده از این کد تمام شده است.');
        }
        if (! empty($coupon['format']) && array_sum(array_map(fn ($l) => (int) $l['amount'], $inFormat)) === 0) {
            $label = ['ebook' => 'کتاب‌های الکترونیک', 'audio' => 'کتاب‌های صوتی', 'print' => 'کتاب‌های چاپی'][$coupon['format']];
            throw new ApiException("این کد فقط برای {$label} است.");
        }
        if (! empty($coupon['excludeSale']) && $base === 0) {
            throw new ApiException('این کد تخفیف برای کتاب‌های تخفیف‌دار قابل استفاده نیست.');
        }
        if (! empty($coupon['min']) && $all < $coupon['min']) {
            throw new ApiException('این کد برای خرید بالای '.Digits::persian(number_format($coupon['min'], 0, '', '٬')).' تومان است.');
        }
        if (! empty($coupon['maxSpend']) && $all > $coupon['maxSpend']) {
            throw new ApiException('این کد برای خرید تا سقف '.Digits::persian(number_format($coupon['maxSpend'], 0, '', '٬')).' تومان است.');
        }
        $off = isset($coupon['percent']) ? (int) round($base * $coupon['percent'] / 100) : (int) ($coupon['amount'] ?? 0);

        return max(0, min($off, $coupon['max'] ?? PHP_INT_MAX, $base));
    }
}
