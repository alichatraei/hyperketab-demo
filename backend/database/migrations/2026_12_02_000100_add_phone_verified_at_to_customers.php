<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// When the customer's mobile was proven by an SMS code (OTP sign-in, or «confirm your mobile» after an email sign-in).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->timestamp('phone_verified_at')->nullable()->after('phone'));
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('phone_verified_at'));
    }
};
