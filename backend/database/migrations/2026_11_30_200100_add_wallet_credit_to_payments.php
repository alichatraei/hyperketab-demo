<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Wallet idempotency. A verified top-up is committed as paid first and credited to TeraWallet afterwards:
// credited_at = when the credit landed (null = still to do, retried by hk:reconcile-payments), wallet_txn = the
// TeraWallet transaction id. Every app wallet note carries a marker ([HK-PAY-id] / [HK-ORD-number]) so a credit or
// debit whose answer was lost is found instead of repeated.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $t) {
            $t->timestamp('credited_at')->nullable()->after('verified_at');
            $t->string('wallet_txn', 40)->nullable()->after('credited_at');
        });

        // top-ups paid before this change were credited in the same step: never credit them again
        DB::table('payments')->where('kind', 'topup')->where('status', 'paid')
            ->update(['credited_at' => DB::raw('COALESCE(verified_at, updated_at, created_at)')]);
    }

    public function down(): void
    {
        Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['credited_at', 'wallet_txn']));
    }
};
