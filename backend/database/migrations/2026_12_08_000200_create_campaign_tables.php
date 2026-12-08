<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «پیام‌های گروهی»: the app's push tokens, the customers' cart and last activity (for segments), campaigns and their
 * per-customer send log (which is also the app's notification inbox, GET /api/v1/me/notifications).
 */
return new class extends Migration
{
    public function up(): void
    {
        // kept apart from `devices` (the reader's 3-device limit): a phone can get news without being a reading device
        Schema::create('push_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->string('device_id', 100)->nullable();
            $t->string('provider', 10);                   // fcm | webpush
            $t->text('token');                            // FCM registration token, or the Web Push subscription (JSON)
            $t->char('token_hash', 64)->unique();         // sha256 of the FCM token / the subscription endpoint
            $t->string('platform', 20)->nullable();
            $t->timestamp('last_seen_at')->nullable();
            $t->timestamps();
            $t->index(['customer_id', 'device_id']);
        });

        Schema::table('customers', function (Blueprint $t) {
            $t->timestamp('last_active_at')->nullable()->after('last_login_at');
            $t->json('cart_items')->nullable();           // [{book_id, format, qty}] — the app's cart, for «سبد خرید پر»
            $t->timestamp('cart_updated_at')->nullable();
        });

        Schema::create('campaigns', function (Blueprint $t) {
            $t->id();
            $t->string('title', 80);
            $t->string('body', 300);
            $t->text('sms_text')->nullable();
            $t->string('link_type', 16)->default('none');  // none | book | category
            $t->foreignId('book_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $t->boolean('send_push')->default(true);       // push + the app's bell
            $t->boolean('send_sms')->default(false);
            $t->string('segment', 24);
            $t->json('segment_params')->nullable();
            $t->timestamp('scheduled_at')->nullable();
            $t->string('status', 12)->default('draft')->index(); // draft | scheduled | sending | sent | cancelled | failed
            $t->timestamp('started_at')->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->unsignedInteger('recipients')->default(0);
            $t->unsignedInteger('push_sent')->default(0);     // customers reached on at least one device
            $t->unsignedInteger('push_failed')->default(0);
            $t->unsignedInteger('push_none')->default(0);     // no device with notifications on: the bell only
            $t->unsignedInteger('push_opened')->default(0);
            $t->unsignedInteger('sms_sent')->default(0);
            $t->unsignedInteger('sms_failed')->default(0);
            $t->unsignedInteger('sms_skipped')->default(0);   // no mobile number, or the number already got it
            $t->string('note', 500)->nullable();              // why it stopped / the last provider error
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('campaign_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('campaign_id')->constrained()->cascadeOnDelete();
            $t->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $t->string('phone', 20)->nullable();
            $t->string('push_status', 10)->nullable()->index(); // pending | sent | failed | none
            $t->unsignedTinyInteger('push_devices')->default(0);
            $t->string('sms_status', 10)->nullable()->index();  // pending | sent | failed | skipped
            $t->string('sms_message_id', 40)->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->string('error', 255)->nullable();
            $t->timestamps();
            $t->unique(['campaign_id', 'customer_id']);
            $t->index(['customer_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('campaign_recipients');
        Schema::dropIfExists('campaigns');
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn(['last_active_at', 'cart_items', 'cart_updated_at']));
        Schema::dropIfExists('push_tokens');
    }
};
