<?php

namespace App\Http\Controllers\Api\V1;

use App\Contracts\WalletGateway;
use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use App\Support\Digits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class WalletController extends Controller
{
    /** GET /wallet → {balance, transactions:[{id, at, amount (signed), type, title}]} — TeraWallet, shared with the website */
    public function show(Request $request, WalletGateway $wallet): JsonResponse
    {
        $wp = (int) $request->user()->wp_user_id;

        return response()->json([
            'balance' => $wallet->balance($wp),
            'transactions' => array_map(fn ($t) => [
                'id' => $t['id'],
                'at' => Carbon::parse($t['date'])->getTimestampMs(),
                'amount' => $t['type'] === 'credit' ? $t['amount'] : -$t['amount'],
                'type' => $t['type'],
                'title' => $t['note'] ?: ($t['type'] === 'credit' ? 'افزایش موجودی' : 'برداشت از کیف پول'),
            ], $wallet->transactions($wp, 50)),
        ]);
    }

    /** POST /wallet/topup {amount} → {paymentUrl, ref} */
    public function topup(Request $request, PaymentService $payments): JsonResponse
    {
        $min = (int) config('hyperketab.wallet.topup_min');
        $max = (int) config('hyperketab.wallet.topup_max');
        $data = $request->validate(['amount' => ['required', 'integer', "min:{$min}", "max:{$max}"], 'return_to' => ['nullable', 'in:app,web']], [
            'amount.min' => 'حداقل مبلغ افزایش موجودی '.Digits::persian(number_format($min, 0, '', '٬')).' تومان است.',
            'amount.max' => 'حداکثر مبلغ افزایش موجودی '.Digits::persian(number_format($max, 0, '', '٬')).' تومان است.',
        ]);
        $r = $payments->startTopup($request->user(), (int) $data['amount'], $data['return_to'] ?? null);

        return response()->json(['paymentUrl' => $r['paymentUrl'], 'ref' => (string) $r['payment']->id], 201);
    }
}
