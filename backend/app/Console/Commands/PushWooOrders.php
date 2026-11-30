<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;

/** Retries copying paid app orders to WooCommerce (when the website was unreachable at payment time). */
class PushWooOrders extends Command
{
    protected $signature = 'hk:push-woo-orders {--limit=50}';

    protected $description = 'Copy paid app orders that are missing on WooCommerce to the website';

    public function handle(OrderService $orders): int
    {
        $pending = Order::with('customer')->whereNotNull('paid_at')->whereNull('wc_order_id')
            ->where('paid_at', '<', now()->subMinutes(2))->orderBy('id')->limit((int) $this->option('limit'))->get();
        $ok = $pending->filter(fn ($o) => $orders->pushToWooCommerce($o))->count();
        $this->info("{$ok}/{$pending->count()} orders copied to WooCommerce.");

        return $ok === $pending->count() ? self::SUCCESS : self::FAILURE;
    }
}
