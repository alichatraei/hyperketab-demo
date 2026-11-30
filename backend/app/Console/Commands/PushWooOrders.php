<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;

/**
 * Retries what a paid app order owes the website when it was unreachable at payment time: the WooCommerce
 * copy of the order, and the coupon's usage count (usage_count + `_used_by`, see OrderService::recordCouponUsage).
 */
class PushWooOrders extends Command
{
    protected $signature = 'hk:push-woo-orders {--limit=50}';

    protected $description = 'Copy paid app orders that are missing on WooCommerce to the website and count their coupons there';

    public function handle(OrderService $orders): int
    {
        $limit = (int) $this->option('limit');
        $pending = Order::with('customer')->whereNotNull('paid_at')->whereNull('wc_order_id')
            ->where('paid_at', '<', now()->subMinutes(2))->orderBy('id')->limit($limit)->get();
        $ok = $pending->filter(fn ($o) => $orders->pushToWooCommerce($o))->count();
        $this->info("{$ok}/{$pending->count()} orders copied to WooCommerce.");

        $coupons = Order::with('customer')->whereNotNull('paid_at')->whereNotNull('coupon')->whereNull('coupon_recorded_at')
            ->where('paid_at', '<', now()->subMinutes(2))->orderBy('id')->limit($limit)->get();
        $counted = $coupons->filter(fn ($o) => $orders->recordCouponUsage($o))->count();
        $this->info("{$counted}/{$coupons->count()} coupon uses counted on the website.");

        return $ok === $pending->count() && $counted === $coupons->count() ? self::SUCCESS : self::FAILURE;
    }
}
