<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Settles payments left half-way. Runs from the scheduler every 10 minutes:
 *  1. Zibal payments whose callback never arrived (closed browser, network drop) or failed half-way stay "pending":
 *     re-verified with Zibal; paid ones are fulfilled exactly once, unpaid ones are marked failed.
 *  2. Paid top-ups not credited to TeraWallet yet (the wallet failed or timed out): the wallet is searched for the
 *     payment's marker first and credited only if it is not there — never twice.
 *  3. Wallet order payments still pending (the debit's outcome was unclear): settled by the order's marker in the
 *     wallet — found → the order is paid, not found → failed (no money was taken).
 */
class ReconcilePayments extends Command
{
    protected $signature = 'hk:reconcile-payments
        {--min-age=20 : only payments older than this many minutes (the customer may still be on the bank page)}
        {--max-age=2880 : ignore Zibal payments older than this many minutes}';

    protected $description = 'Re-verify pending Zibal payments, credit paid top-ups and settle pending wallet payments';

    public function handle(PaymentService $payments, OrderService $orders): int
    {
        $minAge = now()->subMinutes((int) $this->option('min-age'));

        $pending = Payment::query()
            ->where('gateway', 'zibal')
            ->where('status', 'pending')
            ->whereNotNull('track_id')
            ->where('created_at', '<=', $minAge)
            ->where('created_at', '>=', now()->subMinutes((int) $this->option('max-age')))
            ->orderBy('id');

        $paid = $failed = $errors = 0;
        foreach ($pending->cursor() as $p) {
            try {
                $r = $payments->handleCallback((string) $p->track_id, true);
                $r['ok'] ? $paid++ : $failed++;
            } catch (Throwable $e) {
                $errors++;
                Log::warning('Payment reconcile failed', ['payment' => $p->id, 'error' => $e->getMessage()]);
            }
        }

        // no age limit: a verified top-up is owed until it is in the wallet
        $credited = $creditErrors = 0;
        $uncredited = Payment::query()->where('kind', 'topup')->where('status', 'paid')->whereNull('credited_at')->orderBy('id');
        foreach ($uncredited->cursor() as $p) {
            $payments->creditTopup($p) ? $credited++ : $creditErrors++;
        }

        $walletPaid = $walletFailed = 0;
        $stale = Payment::query()->where('gateway', 'wallet')->where('status', 'pending')->where('created_at', '<=', $minAge)->orderBy('id');
        foreach ($stale->cursor() as $p) {
            try {
                match ($orders->resolveWalletPayment($p)) {
                    'paid' => $walletPaid++,
                    'failed' => $walletFailed++,
                    default => null,
                };
            } catch (Throwable $e) {
                $errors++;
                Log::warning('Wallet payment reconcile failed', ['payment' => $p->id, 'error' => $e->getMessage()]);
            }
        }

        $this->info("paid: {$paid} · failed: {$failed} · errors (retried next run): {$errors}");
        $this->info("top-ups credited: {$credited} (retry later: {$creditErrors}) · wallet orders settled: {$walletPaid} · wallet orders voided: {$walletFailed}");

        return self::SUCCESS;
    }
}
