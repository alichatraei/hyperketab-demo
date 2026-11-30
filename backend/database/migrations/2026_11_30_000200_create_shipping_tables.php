<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Print books: printing + packaging cost by number of books, shipping methods, and free-shipping offers
// (amount ≥ X toman or count ≥ Y books → packaging and shipping are zero). Edited in the admin panel.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('packaging_tiers', function (Blueprint $t) {
            $t->id();
            $t->unsignedInteger('min_qty');
            $t->unsignedInteger('max_qty')->nullable();   // null = and more
            $t->unsignedInteger('cost');                  // toman for the whole parcel
            $t->unsignedInteger('per_extra')->default(0); // added per book above min_qty (open-ended tier)
            $t->timestamps();
        });

        Schema::create('shipping_methods', function (Blueprint $t) {
            $t->id();
            $t->string('key', 32)->unique();
            $t->string('title');
            $t->string('eta')->nullable();
            $t->unsignedInteger('cost');
            $t->unsignedInteger('per_extra')->default(0); // added per book after the first
            $t->json('cities')->nullable();               // limit to these cities (e.g. ["تهران"])
            $t->boolean('is_active')->default(true);
            $t->unsignedInteger('sort')->default(0);
            $t->timestamps();
        });

        Schema::create('shipping_offers', function (Blueprint $t) {
            $t->id();
            $t->enum('type', ['amount', 'count']);        // amount: print subtotal ≥ threshold · count: books ≥ threshold
            $t->unsignedInteger('threshold');
            $t->boolean('is_active')->default(true);
            $t->timestamp('starts_at')->nullable();
            $t->timestamp('ends_at')->nullable();
            $t->string('note')->nullable();               // extra text shown under the offer message
            $t->timestamps();
        });

        $now = now();
        DB::table('packaging_tiers')->insert([
            ['min_qty' => 1, 'max_qty' => 1, 'cost' => 15000, 'per_extra' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['min_qty' => 2, 'max_qty' => 2, 'cost' => 22000, 'per_extra' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['min_qty' => 3, 'max_qty' => 5, 'cost' => 30000, 'per_extra' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['min_qty' => 6, 'max_qty' => null, 'cost' => 30000, 'per_extra' => 4000, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('shipping_methods')->insert([
            ['key' => 'post', 'title' => 'پست پیشتاز', 'eta' => '۲ تا ۴ روز کاری', 'cost' => 45000, 'per_extra' => 5000, 'cities' => null, 'is_active' => true, 'sort' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'courier', 'title' => 'پیک فوری', 'eta' => 'تحویل همان روز · فقط تهران', 'cost' => 65000, 'per_extra' => 0, 'cities' => json_encode(['تهران'], JSON_UNESCAPED_UNICODE), 'is_active' => true, 'sort' => 2, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('shipping_offers')->insert([
            ['type' => 'amount', 'threshold' => 300000, 'is_active' => true, 'starts_at' => null, 'ends_at' => null, 'note' => null, 'created_at' => $now, 'updated_at' => $now],
            ['type' => 'count', 'threshold' => 3, 'is_active' => true, 'starts_at' => null, 'ends_at' => null, 'note' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_offers');
        Schema::dropIfExists('shipping_methods');
        Schema::dropIfExists('packaging_tiers');
    }
};
