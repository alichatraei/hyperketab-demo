<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Zibal payments whose callback never arrived (closed browser, network drop) or failed half-way
 * (Zibal or the website unreachable during verify / wallet credit) stay "pending". This re-verifies
 * them with Zibal: paid ones are fulfilled exactly once (order → paid, top-up → TeraWallet credit),
 * unpaid ones are marked failed. Runs from the scheduler every 10 minutes.
 */
class ReconcilePayments extends Command
{
    protected $signature = 'hk:reconcile-payments
        {--min-age=20 : only payments older than this many minutes (the customer may still be on the bank page)}
        {--max-age=2880 : ignore payments older than this many minutes}';

    protected $description = 'Re-verify pending Zibal payments and fulfil the paid ones';

    public function handle(PaymentService $payments): int
    {
        $pending = Payment::query()
            ->where('gateway', 'zibal')
            ->where('status', 'pending')
            ->whereNotNull('track_id')
            ->where('created_at', '<=', now()->subMinutes((int) $this->option('min-age')))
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

        $this->info("paid: {$paid} · failed: {$failed} · errors (retried next run): {$errors}");

        return self::SUCCESS;
    }
}
