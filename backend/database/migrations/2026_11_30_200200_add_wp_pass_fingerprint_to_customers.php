<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// sha256 of the website password hash at sign-in; when the WordPress password changes, the app's tokens are
// revoked (App\Http\Middleware\RevokeOnPasswordChange). null = no password of their own (phone-only accounts).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->string('wp_pass_fingerprint', 64)->nullable()->after('email'));
    }

    public function down(): void
    {
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('wp_pass_fingerprint'));
    }
};
