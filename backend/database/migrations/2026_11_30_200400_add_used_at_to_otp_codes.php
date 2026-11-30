<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// OTP codes are kept for 24 hours (instead of being deleted when replaced) so the codes sent and the wrong guesses
// per phone can be counted; used_at marks the code that signed the customer in.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('otp_codes', function (Blueprint $t) {
            $t->timestamp('used_at')->nullable()->after('expires_at');
            $t->index(['phone', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('otp_codes', function (Blueprint $t) {
            $t->dropIndex(['phone', 'created_at']);
            $t->dropColumn('used_at');
        });
    }
};
