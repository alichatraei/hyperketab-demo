<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// App customers are the website's WordPress users (wp_user_id). This table only keeps what the app needs
// on top of WordPress: tokens (Sanctum), devices, library, reading progress, orders and payments.
// The wallet itself lives in TeraWallet on the website — there is no second balance here.
return new class extends Migration
{
    public function up(): void
    {
        // admins of the panels (super / content)
        Schema::table('users', function (Blueprint $t) {
            $t->enum('role', ['super', 'content'])->default('content')->after('email');
            $t->boolean('is_active')->default(true)->after('role');
        });

        Schema::create('customers', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('wp_user_id')->unique();
            $t->string('name')->nullable();
            $t->string('phone', 20)->nullable()->index();
            $t->string('email')->nullable()->index();
            $t->timestamp('last_login_at')->nullable();
            $t->timestamps();
        });

        Schema::create('otp_codes', function (Blueprint $t) {
            $t->id();
            $t->string('phone', 20)->index();
            $t->string('code_hash');
            $t->unsignedTinyInteger('attempts')->default(0);
            $t->timestamp('expires_at');
            $t->timestamps();
        });

        Schema::create('devices', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->string('device_id', 100);
            $t->string('name')->nullable();
            $t->string('platform', 20)->nullable();   // ios | android | web
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
            $t->unique(['customer_id', 'device_id']);
        });

        Schema::create('entitlements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('book_id')->constrained()->cascadeOnDelete();
            $t->enum('format', ['ebook', 'audio']);
            $t->foreignId('order_id')->nullable();
            $t->timestamps();
            $t->unique(['customer_id', 'book_id', 'format']);
        });

        Schema::create('reading_progress', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('book_id')->constrained()->cascadeOnDelete();
            $t->enum('format', ['ebook', 'audio']);
            $t->unsignedInteger('page')->nullable();
            $t->unsignedInteger('pages')->nullable();
            $t->unsignedInteger('position_sec')->nullable();
            $t->unsignedTinyInteger('progress')->default(0);
            $t->timestamps();
            $t->unique(['customer_id', 'book_id', 'format']);
        });

        Schema::create('annotations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('book_id')->constrained()->cascadeOnDelete();
            $t->string('client_id', 40);
            $t->unsignedInteger('page');
            $t->json('rects');
            $t->text('quote')->nullable();
            $t->string('color', 9)->default('#FCE38A');
            $t->text('note')->nullable();
            $t->timestamps();
            $t->unique(['customer_id', 'book_id', 'client_id']);
        });

        Schema::create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('number', 20)->unique();             // HK-248193
            $t->foreignId('customer_id')->constrained();
            $t->unsignedBigInteger('wc_order_id')->nullable()->index();
            $t->enum('status', ['pending', 'paid', 'processing', 'shipped', 'delivered', 'cancelled', 'returned', 'failed'])->default('pending');
            $t->json('items');                                // [{book_id, format, qty, price, title}]
            $t->unsignedInteger('subtotal');
            $t->unsignedInteger('discount')->default(0);
            $t->string('coupon', 40)->nullable();
            $t->unsignedInteger('coupon_off')->default(0);
            $t->unsignedInteger('packaging')->default(0);
            $t->unsignedInteger('shipping')->default(0);
            $t->unsignedInteger('total');
            $t->boolean('free_shipping')->default(false);
            $t->enum('pay_method', ['wallet', 'gateway']);
            $t->string('ship_method', 32)->nullable();
            $t->json('address')->nullable();
            $t->string('tracking', 40)->nullable();
            $t->timestamp('paid_at')->nullable();
            $t->timestamps();
        });

        Schema::create('payments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained();
            $t->enum('kind', ['order', 'topup']);
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedInteger('amount');                    // toman
            $t->string('gateway', 20)->default('zibal');
            $t->string('track_id', 40)->nullable()->index();
            $t->string('ref_number', 40)->nullable();
            $t->string('card', 20)->nullable();               // masked card from the gateway
            $t->enum('status', ['pending', 'paid', 'failed'])->default('pending');
            $t->json('payload')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->timestamps();
        });

        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $t->string('subject');
            $t->text('body');
            $t->enum('status', ['open', 'answered', 'closed'])->default('open');
            $t->text('answer')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['tickets', 'payments', 'orders', 'annotations', 'reading_progress', 'entitlements', 'devices', 'otp_codes', 'customers'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['role', 'is_active']));
    }
};
