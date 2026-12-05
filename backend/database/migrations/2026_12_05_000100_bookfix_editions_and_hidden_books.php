<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «خلاصه کتاب» editions from the website's BookFix plugin (listed as upcoming until the app can sell them), and
 * books.wc_hidden_at: set when the importer hides a book whose product left the shop, so it re-publishes only those
 * (a book an admin set to draft stays hidden).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_formats', fn (Blueprint $t) => $t->enum('type', ['ebook', 'audio', 'print', 'summary'])->change());
        Schema::table('books', fn (Blueprint $t) => $t->timestamp('wc_hidden_at')->nullable()->after('wc_product_id'));
    }

    public function down(): void
    {
        Schema::table('books', fn (Blueprint $t) => $t->dropColumn('wc_hidden_at'));
        DB::table('book_formats')->where('type', 'summary')->delete();
        Schema::table('book_formats', fn (Blueprint $t) => $t->enum('type', ['ebook', 'audio', 'print'])->change());
    }
};
