<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A paid print order whose stock ran out between checkout and payment: the order stays paid (the customer paid),
// the stock is not taken below zero and the admin panel shows a red «کسری موجودی» badge.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->boolean('stock_short')->default(false)->after('paid_at'));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('stock_short'));
    }
};
