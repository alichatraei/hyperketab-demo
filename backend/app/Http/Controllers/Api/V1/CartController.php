<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CouponService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    /**
     * POST /cart/coupon {code, lines:[{format, amount, sale?}]} → {coupon, off} (same rules as the app's couponDiscount).
     * sale = the line has an old/strike price (matters for coupons with excludeSale). A preview only: orders are
     * priced again from the catalogue.
     */
    public function coupon(Request $request, CouponService $coupons): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'lines' => ['present', 'array', 'max:100'],
            'lines.*.format' => ['required', 'in:ebook,audio,print'],
            'lines.*.amount' => ['required', 'integer', 'min:0'],
            'lines.*.sale' => ['sometimes', 'boolean'],
        ]);
        $coupon = $coupons->find($data['code'], $request->user());
        $off = $coupons->discount($coupon, array_map(fn ($l) => ['format' => $l['format'], 'amount' => (int) $l['amount'], 'sale' => (bool) ($l['sale'] ?? false)], $data['lines']));

        return response()->json(['coupon' => $coupon, 'off' => $off]);
    }

    /**
     * PUT /me/cart {items: [{book_id, format, qty}]} — the app's cart, kept only for «سبد خرید پر» campaigns (the
     * cart itself lives in the app). cart_updated_at moves only when the content changes; [] = empty cart.
     */
    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:100'],
            'items.*.book_id' => ['required', 'integer', 'min:1'],
            'items.*.format' => ['required', 'in:ebook,audio,print'],
            'items.*.qty' => ['sometimes', 'integer', 'min:1', 'max:999'],
        ]);
        $items = collect($data['items'])
            ->map(fn (array $i) => ['book_id' => (int) $i['book_id'], 'format' => $i['format'], 'qty' => (int) ($i['qty'] ?? 1)])
            ->sortBy(fn (array $i) => $i['book_id'].'-'.$i['format'])->values()->all();
        $customer = $request->user();
        if (! $items) {
            $customer->forceFill(['cart_items' => null, 'cart_updated_at' => null]);
        } elseif ($items !== $customer->cart_items) {
            $customer->forceFill(['cart_items' => $items, 'cart_updated_at' => now()]);
        }
        if ($customer->isDirty()) {
            $customer->save();
        }

        return response()->json(['ok' => true]);
    }
}
