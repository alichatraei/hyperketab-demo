<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Book reviews written in the app. One per customer and book; posting again rewrites it and sends it back to
// moderation (status pending). Approved ones are shown next to the website's WooCommerce product reviews.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('book_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');                                   // display name, already shortened («سارا م.»)
            $t->unsignedTinyInteger('stars');                     // 1–5
            $t->text('text');
            $t->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $t->timestamps();
            $t->unique(['book_id', 'customer_id']);
            $t->index(['book_id', 'status']);
            $t->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};
