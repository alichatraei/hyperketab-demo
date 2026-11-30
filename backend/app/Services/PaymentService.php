<?php

namespace App\Services;

use App\Contracts\WalletGateway;
use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\Payments\Zibal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/** Gateway payments (Zibal): wallet top-ups and the callback that settles orders and top-ups. */
class PaymentService
{
    public function __construct(
        private readonly Zibal $zibal,
        private readonly OrderService $orders,
        private readonly WalletGateway $wallet,
    ) {}

    /** @return array{payment: Payment, paymentUrl: string} */
    public function startTopup(Customer $customer, int $amount, ?string $returnTo = null): array
    {
        $payment = Payment::create(['customer_id' => $customer->id, 'kind' => 'topup', 'amount' => $amount, 'gateway' => 'zibal', 'status' => 'pending', 'return_to' => $returnTo]);
        try {
            $trackId = $this->zibal->request($amount, $this->orders->callbackUrl(), 'TOPUP-'.$payment->id, $customer->phone, 'افزایش موجودی کیف پول');
        } catch (RuntimeException $e) {
            Log::error('Zibal request failed (top-up)', ['payment' => $payment->id, 'error' => $e->getMessage()]);
            $payment->update(['status' => 'failed', 'payload' => ['error' => $e->getMessage()]]);
            throw new ApiException('اتصال به درگاه پرداخت ممکن نشد. چند لحظه بعد دوباره تلاش کنید.', 502);
        }
        $payment->update(['track_id' => $trackId]);

        return ['payment' => $payment, 'paymentUrl' => $this->zibal->startUrl($trackId)];
    }

    /**
     * Zibal callback. Verifies once; repeated callbacks for a paid payment change nothing.
     *
     * @return array{ok:bool, kind:?string, order:?string, amount:int, ref:?string}
     */
    public function handleCallback(string $trackId, bool $success): array
    {
        $payment = Payment::where('gateway', 'zibal')->where('track_id', $trackId)->first();
        if (! $payment) {
            return ['ok' => false, 'kind' => null, 'order' => null, 'amount' => 0, 'ref' => null, 'return_to' => null];
        }

        return DB::transaction(function () use ($payment, $success) {
            $p = Payment::whereKey($payment->id)->lockForUpdate()->first();
            if ($p->status === 'paid') {
                return $this->result($p, true);
            }
            if (! $success) {
                $this->fail($p, ['callback' => 'cancelled']);

                return $this->result($p, false);
            }

            $v = $this->zibal->verify((string) $p->track_id);
            if (! $v['paid'] || ($v['amount'] !== null && $v['amount'] !== (int) $p->amount)) {
                if ($v['paid']) {
                    Log::critical('Zibal amount mismatch', ['payment' => $p->id, 'expected' => $p->amount, 'got' => $v['amount']]);
                }
                $this->fail($p, $v);

                return $this->result($p, false);
            }

            $p->update(['status' => 'paid', 'ref_number' => $v['refNumber'], 'card' => $v['cardNumber'], 'verified_at' => now(), 'payload' => $v]);
            if ($p->kind === 'order' && $p->order) {
                $this->orders->markPaid($p->order);
            } elseif ($p->kind === 'topup') {
                $this->wallet->credit(
                    (int) $p->customer->wp_user_id,
                    (int) $p->amount,
                    'افزایش موجودی کیف پول از اپ (زیبال'.($v['refNumber'] ? '، پیگیری '.$v['refNumber'] : '').')',
                    'topup',
                );
            }

            return $this->result($p->refresh(), true);
        });
    }

    private function fail(Payment $p, array $payload): void
    {
        if ($p->status === 'pending') {
            $p->update(['status' => 'failed', 'payload' => $payload]);
        }
        if ($p->kind === 'order' && $p->order && $p->order->status === 'pending') {
            $p->order->update(['status' => 'failed']);
        }
    }

    private function result(Payment $p, bool $ok): array
    {
        return ['ok' => $ok, 'kind' => $p->kind, 'order' => $p->order?->number, 'amount' => (int) $p->amount, 'ref' => $p->ref_number, 'return_to' => $p->return_to];
    }
}
