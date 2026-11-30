<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Models\Order;
use App\Services\WooCommerce\Client as WooCommerce;
use App\Services\WordPress\CouponUsage;
use App\Support\Digits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Discount codes are WooCommerce coupons on the website. They are mapped to the app's Coupon type
 * {code,title,percent?,amount?,max?,min?,format?,expires} and applied with the same rules as the app's
 * couponDiscount() (src/api/index.ts). Optional custom fields on the coupon:
 *   hk_format = ebook|audio|print  (only that format counts)   hk_max = cap in toman (percent coupons)
 */
class CouponService
{
    public function __construct(private readonly WooCommerce $woo, private readonly CouponUsage $usage) {}

    /**
     * Validates the code like WooCommerce (usage limit, per-user limit, e-mail restrictions) and maps it.
     *
     * @return array{code:string,title:string,percent?:float,amount?:int,max?:int,min?:int,format?:string,expires:int}
     */
    public function find(string $code, ?Customer $customer = null): array
    {
        $code = Str::upper(trim(Digits::latin($code)));
        if ($code === '') {
            throw new ApiException('کد تخفیف را وارد کنید.');
        }
        $wc = $this->woo->findCoupon($code);
        if (! $wc) {
            throw new ApiException('کد تخفیف معتبر نیست.');
        }
        // paid app orders whose use is not on the website yet (recording failed, retried by hk:push-woo-orders)
        $unrecorded = fn () => Order::where('coupon', $code)->whereNotNull('paid_at')->whereNull('coupon_recorded_at');
        $limit = (int) ($wc['usage_limit'] ?? 0);
        if ($limit > 0 && (int) ($wc['usage_count'] ?? 0) + $unrecorded()->count() >= $limit) {
            throw new ApiException('ظرفیت استفاده از این کد تخفیف تمام شده است.');
        }
        $perUser = (int) ($wc['usage_limit_per_user'] ?? 0);
        if ($perUser > 0 && $customer && $this->usesBy($code, $wc, $customer) + $unrecorded()->where('customer_id', $customer->id)->count() >= $perUser) {
            throw new ApiException($perUser === 1 ? 'شما قبلاً از این کد تخفیف استفاده کرده‌اید.' : 'سقف استفاده شما از این کد تخفیف پر شده است.');
        }
        $emails = array_map('strtolower', (array) ($wc['email_restrictions'] ?? []));
        if ($emails && ! in_array(strtolower((string) $customer?->email), $emails, true)) {
            throw new ApiException('این کد تخفیف برای حساب شما نیست.');
        }

        $meta = collect($wc['meta_data'] ?? [])->mapWithKeys(fn ($m) => [ltrim((string) ($m['key'] ?? ''), '_') => $m['value'] ?? null]);
        $type = (string) ($wc['discount_type'] ?? 'fixed_cart');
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
        if ($format) {
            $coupon['format'] = $format;
        }
        // the app compares with Date.now(): ms; no expiry → one year ahead
        $coupon['expires'] = ($expires ?? now()->addYear())->getTimestampMs();

        return $coupon;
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
     * @param  list<array{format:string, amount:int}>  $lines
     */
    public function discount(array $coupon, array $lines): int
    {
        $all = array_sum(array_column($lines, 'amount'));
        $base = array_sum(array_map(fn ($l) => empty($coupon['format']) || $l['format'] === $coupon['format'] ? (int) $l['amount'] : 0, $lines));
        if ($coupon['expires'] < now()->getTimestampMs()) {
            throw new ApiException('مهلت استفاده از این کد تمام شده است.');
        }
        if (! empty($coupon['format']) && $base === 0) {
            $label = ['ebook' => 'کتاب‌های الکترونیک', 'audio' => 'کتاب‌های صوتی', 'print' => 'کتاب‌های چاپی'][$coupon['format']];
            throw new ApiException("این کد فقط برای {$label} است.");
        }
        if (! empty($coupon['min']) && $all < $coupon['min']) {
            throw new ApiException('این کد برای خرید بالای '.Digits::persian(number_format($coupon['min'], 0, '', '٬')).' تومان است.');
        }
        $off = isset($coupon['percent']) ? (int) round($base * $coupon['percent'] / 100) : (int) ($coupon['amount'] ?? 0);

        return max(0, min($off, $coupon['max'] ?? PHP_INT_MAX, $all));
    }
}
