<?php

namespace App\Services;

use App\Contracts\WalletGateway;
use App\Exceptions\ApiException;
use App\Exceptions\InsufficientBalance;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Customer;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\Zibal;
use App\Services\WooCommerce\Client as WooCommerce;
use App\Services\WordPress\CouponUsage;
use App\Support\Digits;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * App orders. Every price is recomputed here from book_formats (the client's numbers are never used),
 * packaging + shipping come from ShippingCalculator, coupons from WooCommerce. Paid orders grant the
 * digital formats and are copied to WooCommerce so the website's reports include them.
 *
 * Money fields follow the app's Order type: subtotal at list price (old price when discounted),
 * discount = list − sale price, total = subtotal − discount − coupon_off + packaging + shipping.
 */
class OrderService
{
    public function __construct(
        private readonly ShippingCalculator $shipping,
        private readonly CouponService $coupons,
        private readonly WalletGateway $wallet,
        private readonly Zibal $zibal,
        private readonly WooCommerce $woo,
        private readonly CouponUsage $couponUsage,
    ) {}

    /**
     * @param  list<array{book_id:int|string, format:string, qty?:int}>  $items
     * @param  array<string,mixed>|null  $address  {receiver, phone, province, city, line, plaque, unit, postal, title}
     * @return array{order: Order, paymentUrl: ?string}
     */
    public function create(Customer $customer, array $items, ?string $coupon, ?string $shipMethod, ?array $address, string $pay, ?int $expectedTotal = null, ?string $returnTo = null): array
    {
        $totals = $this->quote($customer, $items, $coupon, $shipMethod, $address);
        if ($expectedTotal !== null && $expectedTotal !== $totals['total']) {
            throw new ApiException('مبلغ سفارش تغییر کرده است. سبد خرید را دوباره بررسی کنید.', 409, ['total' => $totals['total']]);
        }

        if ($pay === 'wallet' && $totals['total'] > 0) {
            $balance = $this->wallet->balance($customer->wp_user_id);
            if ($balance < $totals['total']) {
                throw new InsufficientBalance($balance, $totals['total']);
            }
        }

        $order = Order::create([
            'number' => $this->newNumber(),
            'customer_id' => $customer->id,
            'status' => 'pending',
            'items' => $totals['lines'],
            'subtotal' => $totals['subtotal'],
            'discount' => $totals['discount'],
            'coupon' => $totals['coupon'],
            'coupon_off' => $totals['coupon_off'],
            'packaging' => $totals['packaging'],
            'shipping' => $totals['shipping'],
            'total' => $totals['total'],
            'free_shipping' => $totals['free_shipping'],
            'pay_method' => $pay,
            'ship_method' => $totals['ship_method'],
            'address' => $totals['print_count'] > 0 ? $address : null,
        ]);

        if ($totals['total'] === 0) {
            return ['order' => $this->markPaid($order), 'paymentUrl' => null];
        }

        if ($pay === 'wallet') {
            try {
                $txn = $this->wallet->debit($customer->wp_user_id, $order->total, "پرداخت سفارش {$order->number} (اپ هایپر کتاب)");
            } catch (Throwable $e) {
                $order->update(['status' => 'failed']);
                throw $e;
            }
            Payment::create([
                'customer_id' => $customer->id, 'kind' => 'order', 'order_id' => $order->id, 'amount' => $order->total,
                'gateway' => 'wallet', 'ref_number' => $txn, 'status' => 'paid', 'verified_at' => now(),
            ]);

            return ['order' => $this->markPaid($order), 'paymentUrl' => null];
        }

        $payment = Payment::create(['customer_id' => $customer->id, 'kind' => 'order', 'order_id' => $order->id, 'amount' => $order->total, 'gateway' => 'zibal', 'status' => 'pending', 'return_to' => $returnTo]);
        try {
            $trackId = $this->zibal->request($order->total, $this->callbackUrl(), $order->number, $customer->phone, "سفارش {$order->number}");
        } catch (RuntimeException $e) {
            Log::error('Zibal request failed', ['order' => $order->number, 'error' => $e->getMessage()]);
            $payment->update(['status' => 'failed', 'payload' => ['error' => $e->getMessage()]]);
            $order->update(['status' => 'failed']);
            throw new ApiException('اتصال به درگاه پرداخت ممکن نشد. چند لحظه بعد دوباره تلاش کنید.', 502);
        }
        $payment->update(['track_id' => $trackId]);

        return ['order' => $order, 'paymentUrl' => $this->zibal->startUrl($trackId)];
    }

    /**
     * Prices a cart without creating anything.
     *
     * @return array{lines:list<array>, subtotal:int, discount:int, coupon:?string, coupon_off:int, packaging:int, shipping:int, total:int, free_shipping:bool, ship_method:?string, print_count:int, print_amount:int, offer:array}
     */
    public function quote(Customer $customer, array $items, ?string $coupon = null, ?string $shipMethod = null, ?array $address = null): array
    {
        $lines = $this->lines($customer, $items);
        $subtotal = $lines->sum(fn ($l) => $l['list_price'] * $l['qty']);
        $net = $lines->sum(fn ($l) => $l['price'] * $l['qty']);
        $print = $lines->where('format', 'print');
        $printAmount = $print->sum(fn ($l) => $l['price'] * $l['qty']);
        $printCount = $print->sum('qty');

        $couponCode = null;
        $couponOff = 0;
        if ($coupon !== null && trim($coupon) !== '') {
            $c = $this->coupons->find($coupon, $customer);
            $couponOff = $this->coupons->discount($c, $lines->map(fn ($l) => ['format' => $l['format'], 'amount' => $l['price'] * $l['qty']])->values()->all());
            $couponCode = $c['code'];
        }

        $quote = ['packaging' => 0, 'shipping' => 0, 'method' => null, 'free' => false, 'offer' => $this->shipping->offerStatus($printAmount, $printCount)];
        if ($printCount > 0) {
            $city = trim((string) ($address['city'] ?? ''));
            if ($city === '' || trim((string) ($address['line'] ?? '')) === '') {
                throw new ApiException('برای ارسال کتاب چاپی، نشانی کامل را وارد کنید.');
            }
            $methods = $this->shipping->methodsFor($city);
            if ($methods->isEmpty()) {
                throw new ApiException('برای این شهر روش ارسالی در دسترس نیست.');
            }
            if ($shipMethod && ! $methods->firstWhere('key', $shipMethod)) {
                throw new ApiException('روش ارسال انتخاب‌شده برای این شهر در دسترس نیست.');
            }
            $quote = $this->shipping->quote($printAmount, $printCount, $shipMethod, $city);
        }

        return [
            'lines' => $lines->map(fn ($l) => collect($l)->except('list_price')->all())->values()->all(),
            'subtotal' => $subtotal,
            'discount' => $subtotal - $net,
            'coupon' => $couponCode,
            'coupon_off' => $couponOff,
            'packaging' => $quote['packaging'],
            'shipping' => $quote['shipping'],
            'total' => max(0, $net - $couponOff) + $quote['packaging'] + $quote['shipping'],
            'free_shipping' => (bool) $quote['free'],
            'ship_method' => $quote['method'],
            'print_count' => $printCount,
            'print_amount' => $printAmount,
            'offer' => $quote['offer'],
        ];
    }

    /** Grants the order (idempotent): entitlements, status, paid_at, then the coupon's website usage and the WooCommerce copy. */
    public function markPaid(Order $order): Order
    {
        $order = DB::transaction(function () use ($order) {
            $o = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($o->paid_at) {
                return $o;
            }
            $items = collect($o->items);
            foreach ($items->whereIn('format', ['ebook', 'audio']) as $it) {
                Entitlement::firstOrCreate(
                    ['customer_id' => $o->customer_id, 'book_id' => $it['book_id'], 'format' => $it['format']],
                    ['order_id' => $o->id],
                );
            }
            foreach ($items as $it) {
                Book::whereKey($it['book_id'])->increment('sales', (int) $it['qty']);
                if ($it['format'] === 'print') {
                    BookFormat::whereKey($it['format_id'])->whereNotNull('stock')->decrement('stock', (int) $it['qty']);
                }
            }
            $o->update([
                'status' => $items->contains(fn ($i) => $i['format'] === 'print') ? 'processing' : 'delivered',
                'paid_at' => now(),
            ]);

            return $o;
        });

        if ($order->coupon && ! $order->coupon_recorded_at) {
            $this->recordCouponUsage($order);
        }
        if (! $order->wc_order_id) {
            $this->pushToWooCommerce($order);
        }

        return $order->refresh();
    }

    /**
     * Counts the order's coupon on the website exactly once (usage_count + `_used_by`, see CouponUsage): the
     * WooCommerce copy carries the discount as a fee line, so WooCommerce does not. Never breaks a payment —
     * failures (e.g. a read-only database user) are logged and retried by `hk:push-woo-orders`.
     */
    public function recordCouponUsage(Order $order): bool
    {
        if (! $order->coupon || ! $order->paid_at || $order->coupon_recorded_at) {
            return true;
        }
        try {
            return DB::transaction(function () use ($order) {
                $o = Order::with('customer')->whereKey($order->id)->lockForUpdate()->firstOrFail();
                if ($o->coupon_recorded_at) {
                    return true;
                }
                $wpUserId = $o->customer?->wp_user_id ? (int) $o->customer->wp_user_id : null;
                if (! $this->couponUsage->record($o->coupon, $wpUserId, $o->customer?->email)) {
                    // deleted on the website since: nothing left to count, do not retry forever
                    Log::warning('Coupon not found on the website; its use was not counted', ['order' => $o->number, 'coupon' => $o->coupon]);
                }
                $o->update(['coupon_recorded_at' => now()]);
                $order->setAttribute('coupon_recorded_at', $o->coupon_recorded_at);

                return true;
            });
        } catch (Throwable $e) {
            Log::warning('Recording coupon usage on the website failed', ['order' => $order->number, 'coupon' => $order->coupon, 'error' => $e->getMessage()]);

            return false;
        }
    }

    /** Copies a paid order to WooCommerce; failures are logged and retried by `hk:push-woo-orders`. */
    public function pushToWooCommerce(Order $order): bool
    {
        try {
            $order->update(['wc_order_id' => $this->woo->createOrder($order->loadMissing('customer'))]);

            return true;
        } catch (Throwable $e) {
            Log::error('WooCommerce order copy failed', ['order' => $order->number, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function callbackUrl(): string
    {
        return config('hyperketab.zibal.callback') ?: route('payments.zibal.callback');
    }

    /** @return Collection<int, array> */
    private function lines(Customer $customer, array $items): Collection
    {
        $wanted = [];
        foreach ($items as $it) {
            $bookId = (int) ($it['book_id'] ?? $it['bookId'] ?? 0);
            $format = (string) ($it['format'] ?? '');
            if (! in_array($format, ['ebook', 'audio', 'print'], true) || $bookId <= 0) {
                throw new ApiException('یکی از اقلام سبد خرید نامعتبر است.');
            }
            $key = $bookId.':'.$format;
            $qty = $format === 'print' ? max(1, (int) ($it['qty'] ?? 1)) : 1;
            $wanted[$key] = ['book_id' => $bookId, 'format' => $format, 'qty' => $format === 'print' ? min(10, ($wanted[$key]['qty'] ?? 0) + $qty) : 1];
        }
        if (! $wanted) {
            throw new ApiException('سبد خرید خالی است.');
        }

        $formats = BookFormat::with('book')->where('is_active', true)
            ->whereIn('book_id', array_unique(array_column($wanted, 'book_id')))
            ->get()->keyBy(fn ($f) => $f->book_id.':'.$f->type);
        $owned = $customer->entitlements()->get(['book_id', 'format'])->map(fn ($e) => $e->book_id.':'.$e->format)->all();

        $lines = collect();
        foreach ($wanted as $key => $w) {
            $f = $formats->get($key);
            if (! $f || $f->book?->status !== 'published') {
                throw new ApiException('یکی از کتاب‌های سبد خرید دیگر در فروش نیست. سبد را به‌روز کنید.');
            }
            if ($w['format'] !== 'print' && in_array($key, $owned, true)) {
                continue; // already in the library
            }
            if ($w['format'] === 'print' && $f->stock !== null && $f->stock < $w['qty']) {
                throw new ApiException($f->stock > 0
                    ? 'از نسخه چاپی «'.$f->book->title.'» فقط '.Digits::persian($f->stock).' عدد موجود است.'
                    : 'نسخه چاپی «'.$f->book->title.'» ناموجود است.');
            }
            $lines->push([
                'book_id' => $f->book_id,
                'format' => $f->type,
                'format_id' => $f->id,
                'qty' => $w['qty'],
                'price' => (int) $f->price,
                'old_price' => $f->old_price && $f->old_price > $f->price ? (int) $f->old_price : null,
                'list_price' => max((int) $f->price, (int) $f->old_price),
                'title' => $f->book->title,
                'wc_product_id' => $f->wc_product_id,
            ]);
        }
        if ($lines->isEmpty()) {
            throw new ApiException('همه کتاب‌های این سبد را قبلاً خریده‌اید و در کتابخانه شما هستند.');
        }

        return $lines;
    }

    private function newNumber(): string
    {
        do {
            $number = 'HK-'.random_int(100000, 999999);
        } while (Order::where('number', $number)->exists());

        return $number;
    }
}
