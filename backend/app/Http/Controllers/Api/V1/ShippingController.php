<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BookFormat;
use App\Services\ShippingCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ShippingController extends Controller
{
    public function __construct(private readonly ShippingCalculator $calc) {}

    /** GET /shipping/rules — same JSON as the app's ShippingRules */
    public function rules(): JsonResponse
    {
        return response()->json($this->calc->rules());
    }

    /** POST /shipping/quote {lines:[{book_id,format,qty}]} or {print_amount, print_count}, method?, city? */
    public function quote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lines' => ['sometimes', 'array', 'max:50'],
            'lines.*.book_id' => ['required_without:lines.*.bookId', 'integer'],
            'lines.*.bookId' => ['sometimes', 'integer'],
            'lines.*.format' => ['required', 'in:ebook,audio,print'],
            'lines.*.qty' => ['sometimes', 'integer', 'min:1', 'max:10'],
            'print_amount' => ['required_without:lines', 'integer', 'min:0'],
            'print_count' => ['required_without:lines', 'integer', 'min:0', 'max:100'],
            'method' => ['nullable', 'string', 'max:32'],
            'city' => ['nullable', 'string', 'max:60'],
        ]);

        if (isset($data['lines'])) {
            $print = collect($data['lines'])->where('format', 'print');
            $prices = BookFormat::where('type', 'print')->where('is_active', true)
                ->whereIn('book_id', $print->map(fn ($l) => $l['book_id'] ?? $l['bookId'] ?? 0))
                ->pluck('price', 'book_id');
            $amount = $count = 0;
            foreach ($print as $l) {
                $id = $l['book_id'] ?? $l['bookId'] ?? 0;
                if (isset($prices[$id])) {
                    $qty = (int) ($l['qty'] ?? 1);
                    $amount += $prices[$id] * $qty;
                    $count += $qty;
                }
            }
        } else {
            $amount = (int) $data['print_amount'];
            $count = (int) $data['print_count'];
        }

        $quote = $this->calc->quote($amount, $count, $data['method'] ?? null, $data['city'] ?? null);
        $methods = $this->calc->methodsFor($data['city'] ?? null)->map(fn ($m) => array_filter([
            'key' => $m->key, 'title' => $m->title, 'eta' => $m->eta ?? '', 'cost' => $m->cost,
            'perExtra' => $m->per_extra ?: null, 'cities' => $m->cities ?: null,
        ], fn ($v) => $v !== null))->values();

        return response()->json($quote + ['printAmount' => $amount, 'printCount' => $count, 'methods' => $methods]);
    }
}
