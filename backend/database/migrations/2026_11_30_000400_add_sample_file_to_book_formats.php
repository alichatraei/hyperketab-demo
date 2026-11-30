<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Free sample = a separate short PDF encrypted with its OWN key, so non-buyers never receive the full book's key.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_formats', function (Blueprint $t) {
            $t->string('sample_path')->nullable()->after('file_kind');
            $t->text('sample_key')->nullable()->after('sample_path');
        });
    }

    public function down(): void
    {
        Schema::table('book_formats', fn (Blueprint $t) => $t->dropColumn(['sample_path', 'sample_key']));
    }
};
