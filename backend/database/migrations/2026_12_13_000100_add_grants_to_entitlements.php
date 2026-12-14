<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An edition given by an admin (no order): who gave it and why, kept with the entitlement. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('entitlements', function (Blueprint $t) {
            $t->foreignId('granted_by')->nullable()->after('order_id')->constrained('users')->nullOnDelete();
            $t->string('note', 255)->nullable()->after('granted_by');
        });
    }

    public function down(): void
    {
        Schema::table('entitlements', function (Blueprint $t) {
            $t->dropConstrainedForeignId('granted_by');
            $t->dropColumn('note');
        });
    }
};
