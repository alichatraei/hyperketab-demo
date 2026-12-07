<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Web reader pages (ReaderPages): an ebook's PDF, and its free sample, split into encrypted one-page PDFs that the web
 * app fetches one at a time, each stamped with its reader's account. book_formats.pages holds where they are and their
 * key (encrypted with APP_KEY); pages_status: null (never built) · pending · working · ready · failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_formats', function (Blueprint $t) {
            $t->text('pages')->nullable()->after('sample_key');
            $t->string('pages_status', 16)->nullable()->after('pages');
            $t->string('pages_error', 500)->nullable()->after('pages_status');
            $t->unsignedTinyInteger('pages_attempts')->default(0)->after('pages_error');
            $t->timestamp('pages_started_at')->nullable()->after('pages_attempts');
        });
    }

    public function down(): void
    {
        Schema::table('book_formats', fn (Blueprint $t) => $t->dropColumn(['pages', 'pages_status', 'pages_error', 'pages_attempts', 'pages_started_at']));
    }
};
