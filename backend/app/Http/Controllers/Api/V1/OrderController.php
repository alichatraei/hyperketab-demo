<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class OrderController extends Controller
{
    /**
     * POST /orders {items:[{book_id|bookId, format, qty}], coupon?, ship?, address?, pay: wallet|gateway, expected?:{total}}
     * → 201 {order, orderId, paymentUrl?}. Wallet orders are paid immediately; gateway orders return Zibal's URL.
     */
    public function store(Request $request, OrderService $orders): JsonResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.book_id' => ['required_without:items.*.bookId'],
            'items.*.bookId' => ['nullable'],
            'items.*.format' => ['required', 'in:ebook,audio,print'],
            'items.*.qty' => ['nullable', 'integer', 'min:1', 'max:10'],
            'coupon' => ['nullable', 'string', 'max:40'],
            'ship' => ['nullable', 'string', 'max:32'],
            'address' => ['nullable', 'array'],
            'address.title' => ['nullable', 'string', 'max:60'],
            'address.receiver' => ['nullable', 'string', 'max:100'],
            'address.phone' => ['nullable', 'string', 'max:20'],
            'address.province' => ['nullable', 'string', 'max:60'],
            'address.city' => ['nullable', 'string', 'max:60'],
            'address.line' => ['nullable', 'string', 'max:300'],
            'address.plaque' => ['nullable', 'string', 'max:20'],
            'address.unit' => ['nullable', 'string', 'max:20'],
            'address.postal' => ['nullable', 'string', 'max:20'],
            'pay' => ['required', 'in:wallet,gateway'],
            'expected.total' => ['nullable', 'integer', 'min:0'],
            'return_to' => ['nullable', 'in:app,web'],
        ]);
        $address = isset($data['address']) ? collect($data['address'])->only(['title', 'receiver', 'phone', 'province', 'city', 'line', 'plaque', 'unit', 'postal'])->all() : null;

        $result = $orders->create(
            $request->user(),
            $data['items'],
            $data['coupon'] ?? null,
            $data['ship'] ?? null,
            $address,
            $data['pay'],
            isset($data['expected']['total']) ? (int) $data['expected']['total'] : null,
            $data['return_to'] ?? null,
        );

        return response()->json([
            'order' => (new OrderResource($result['order']))->resolve($request),
            'orderId' => $result['order']->number,
            'paymentUrl' => $result['paymentUrl'],
        ], 201);
    }

    /** GET /orders */
    public function index(Request $request): AnonymousResourceCollection
    {
        return OrderResource::collection($request->user()->orders()->where('status', '!=', 'failed')->latest('id')->paginate(30));
    }

    /** GET /orders/{number} */
    public function show(Request $request, string $number): OrderResource
    {
        return new OrderResource($request->user()->orders()->where('number', $number)->firstOrFail());
    }
}
