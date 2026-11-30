<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\CouponService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CartController extends Controller
{
    /** POST /cart/coupon {code, lines:[{format, amount}]} → {coupon, off} (same rules as the app's couponDiscount) */
    public function coupon(Request $request, CouponService $coupons): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:40'],
            'lines' => ['present', 'array', 'max:100'],
            'lines.*.format' => ['required', 'in:ebook,audio,print'],
            'lines.*.amount' => ['required', 'integer', 'min:0'],
        ]);
        $coupon = $coupons->find($data['code'], $request->user()?->email);
        $off = $coupons->discount($coupon, array_map(fn ($l) => ['format' => $l['format'], 'amount' => (int) $l['amount']], $data['lines']));

        return response()->json(['coupon' => $coupon, 'off' => $off]);
    }
}
