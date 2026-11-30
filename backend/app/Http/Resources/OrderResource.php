<?php

namespace App\Http\Resources;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The app's Order type (src/state/store.tsx): id = order number, money in toman, times in ms.
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /** single objects are returned bare; lists keep {data: […]} */
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->number,
            'at' => $this->created_at?->getTimestampMs(),
            'status' => $this->status,
            'items' => collect($this->items)->map(fn ($i) => [
                'bookId' => (string) $i['book_id'],
                'format' => $i['format'],
                'qty' => (int) $i['qty'],
                'price' => (int) $i['price'],
                'title' => $i['title'] ?? null,
            ])->values()->all(),
            'subtotal' => (int) $this->subtotal,
            'discount' => (int) $this->discount,
            'coupon' => $this->coupon,
            'couponOff' => (int) $this->coupon_off,
            'packaging' => (int) $this->packaging,
            'shipping' => (int) $this->shipping,
            'freeShipping' => (bool) $this->free_shipping,
            'total' => (int) $this->total,
            'pay' => $this->pay_method,
            'ship' => $this->ship_method,
            'address' => $this->address,
            'tracking' => $this->tracking,
            'paidAt' => $this->paid_at?->getTimestampMs(),
        ];
    }
}
