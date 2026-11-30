<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// App orders send the coupon to WooCommerce as a fee line, so the website's usage counter is updated by the app
// itself (OrderService::recordCouponUsage). null = not counted on the website yet → retried by hk:push-woo-orders.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $t) {
            $t->timestamp('coupon_recorded_at')->nullable()->after('coupon_off');
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('coupon_recorded_at'));
    }
};
