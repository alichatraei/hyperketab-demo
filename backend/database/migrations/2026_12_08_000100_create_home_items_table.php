<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «صفحه اصلی اپ»: the top slider and the in-scroll slots of the app's home screen (GET /api/v1/home).
 * placement: slider | slot1..slot4; kind: banner (image + link) | books (a row of one category's books).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('home_items', function (Blueprint $t) {
            $t->id();
            $t->string('placement', 16)->index();
            $t->string('kind', 16)->default('banner');
            $t->string('title', 120)->nullable();
            $t->string('image_path')->nullable();
            $t->unsignedSmallInteger('image_w')->nullable();
            $t->unsignedSmallInteger('image_h')->nullable();
            $t->string('link_type', 16)->default('none');
            $t->foreignId('book_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $t->string('url', 500)->nullable();
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->unsignedSmallInteger('sort')->default(0);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('home_items');
    }
};
