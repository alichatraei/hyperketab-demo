<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Catalogue managed in the content panel. Every sellable format can be linked to a WooCommerce product
// (wc_product_id) so the website and the app share prices, stock and order reports.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('slug')->unique();
            $t->string('icon_key')->nullable();   // novel, psy, kids… (app category illustration)
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('books', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->string('slug')->unique();
            $t->string('author')->nullable();
            $t->string('translator')->nullable();
            $t->string('narrator')->nullable();
            $t->string('publisher')->nullable();
            $t->unsignedSmallInteger('year')->nullable();      // Jalali year
            $t->string('isbn', 32)->nullable();
            $t->unsignedInteger('pages')->nullable();
            $t->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $t->json('tags')->nullable();
            $t->longText('description')->nullable();   // shop descriptions can be long HTML (well over 64 KB)
            $t->string('cover_path', 1000)->nullable();   // a full WooCommerce image URL can be long (URL-encoded Persian names)
            $t->decimal('rating', 2, 1)->default(0);
            $t->unsignedInteger('reviews_count')->default(0);
            $t->unsignedInteger('sales')->default(0);
            $t->enum('status', ['draft', 'published'])->default('draft');
            $t->unsignedBigInteger('wc_product_id')->nullable()->index(); // product it was imported from
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('book_formats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('book_id')->constrained()->cascadeOnDelete();
            $t->enum('type', ['ebook', 'audio', 'print']);
            $t->unsignedInteger('price');                       // toman
            $t->unsignedInteger('old_price')->nullable();       // toman, shown struck-through
            $t->string('meta')->nullable();                     // «PDF · ۲۲۴ صفحه», «رقعی · شومیز»…
            $t->boolean('is_active')->default(true);
            $t->unsignedBigInteger('wc_product_id')->nullable()->index();
            // print
            $t->integer('stock')->nullable();
            // ebook (encrypted at upload; key stored encrypted with APP_KEY)
            $t->string('file_path')->nullable();
            $t->text('file_key')->nullable();
            $t->string('file_iv', 32)->nullable();
            $t->unsignedBigInteger('file_size')->nullable();
            $t->string('file_kind', 8)->nullable();             // pdf | epub
            $t->boolean('allow_text_mode')->default(true);
            // audio
            $t->unsignedInteger('duration_sec')->nullable();
            $t->unsignedInteger('sample_sec')->default(300);
            $t->timestamps();
            $t->unique(['book_id', 'type']);
        });

        Schema::create('audio_chapters', function (Blueprint $t) {
            $t->id();
            $t->foreignId('book_format_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('sort')->default(0);
            $t->string('title');
            $t->unsignedInteger('duration_sec')->default(0);
            $t->string('file_path')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audio_chapters');
        Schema::dropIfExists('book_formats');
        Schema::dropIfExists('books');
        Schema::dropIfExists('categories');
    }
};
