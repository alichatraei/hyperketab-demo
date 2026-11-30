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
}
