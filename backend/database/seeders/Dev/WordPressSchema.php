<?php

namespace Database\Seeders\Dev;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

/**
 * The website tables this backend reads/writes (WordPress users + usermeta, the TeraWallet ledger,
 * WooCommerce products, coupons (shop_coupon posts + postmeta) and terms), with the same columns as on hyperketab.com.
 * Used by the tests (in-memory sqlite) and by `hk:dev-demo` (a local sqlite stand-in for the site).
 * Never run against the real WordPress database.
 */
class WordPressSchema
{
    public static function create(Builder $s): void
    {
        $s->create('wp_users', function (Blueprint $t) {
            $t->bigIncrements('ID');
            $t->string('user_login', 60)->default('');
            $t->string('user_pass')->default('');
            $t->string('user_nicename', 50)->default('');
            $t->string('user_email', 100)->default('');
            $t->string('user_url', 100)->default('');
            $t->dateTime('user_registered')->nullable();
            $t->string('user_activation_key')->default('');
            $t->integer('user_status')->default(0);
            $t->string('display_name', 250)->default('');
        });
        $s->create('wp_usermeta', function (Blueprint $t) {
            $t->bigIncrements('umeta_id');
            $t->unsignedBigInteger('user_id')->default(0);
            $t->string('meta_key')->nullable();
            $t->longText('meta_value')->nullable();
        });
        $s->create('wp_woo_wallet_transactions', function (Blueprint $t) {
            $t->bigIncrements('transaction_id');
            $t->unsignedBigInteger('blog_id')->default(1);
            $t->unsignedBigInteger('user_id');
            $t->string('type', 200);
            $t->string('category', 50)->default('other');
            $t->decimal('amount', 16, 8);
            $t->decimal('original_amount', 16, 8)->nullable();
            $t->string('original_currency', 10)->nullable();
            $t->decimal('original_rate', 16, 8)->nullable();
            $t->tinyInteger('mode')->default(0);
            $t->string('currency', 20);
            $t->longText('details')->nullable();
            $t->boolean('deleted')->default(false);
            $t->dateTime('date');
            $t->unsignedBigInteger('created_by')->default(1);
        });
        $s->create('wp_woo_wallet_transaction_meta', function (Blueprint $t) {
            $t->bigIncrements('meta_id');
            $t->unsignedBigInteger('transaction_id');
            $t->string('meta_key')->nullable();
            $t->longText('meta_value')->nullable();
        });
        $s->create('wp_posts', function (Blueprint $t) {
            $t->bigIncrements('ID');
            $t->unsignedBigInteger('post_author')->default(0);
            $t->dateTime('post_date_gmt')->nullable();
            $t->longText('post_content')->default('');
            $t->text('post_title')->default('');
            $t->text('post_excerpt')->default('');
            $t->string('post_status', 20)->default('publish');
            $t->string('post_name', 200)->default('');
            $t->unsignedBigInteger('post_parent')->default(0);
            $t->string('guid')->default('');
            $t->string('post_type', 20)->default('post');
            $t->string('post_mime_type', 100)->default('');
        });
        $s->create('wp_postmeta', function (Blueprint $t) {
            $t->bigIncrements('meta_id');
            $t->unsignedBigInteger('post_id')->default(0);
            $t->string('meta_key')->nullable();
            $t->longText('meta_value')->nullable();
        });
        $s->create('wp_terms', function (Blueprint $t) {
            $t->bigIncrements('term_id');
            $t->string('name', 200)->default('');
            $t->string('slug', 200)->default('');
        });
        $s->create('wp_term_taxonomy', function (Blueprint $t) {
            $t->bigIncrements('term_taxonomy_id');
            $t->unsignedBigInteger('term_id')->default(0);
            $t->string('taxonomy', 32)->default('');
            $t->longText('description')->default('');
            $t->unsignedBigInteger('parent')->default(0);
            $t->bigInteger('count')->default(0);
        });
        $s->create('wp_term_relationships', function (Blueprint $t) {
            $t->unsignedBigInteger('object_id');
            $t->unsignedBigInteger('term_taxonomy_id');
            $t->integer('term_order')->default(0);
        });
    }

    /** The demo coupons of the fake WooCommerce client (App\Services\WooCommerce\Client::FAKE_COUPONS), as website rows. */
    public const DEMO_COUPONS = [
        'hyper10' => ['discount_type' => 'percent', 'coupon_amount' => '10', 'hk_max' => '50000'],
        'audio20' => ['discount_type' => 'percent', 'coupon_amount' => '20', 'hk_format' => 'audio'],
        'welcome' => ['discount_type' => 'fixed_cart', 'coupon_amount' => '25000', 'minimum_amount' => '100000'],
    ];

    /**
     * A WooCommerce coupon as WooCommerce stores it: a shop_coupon post titled with the code + its postmeta
     * (usage_count, usage_limit, usage_limit_per_user, …; `_used_by` rows are added per use). Returns the post ID.
     *
     * @param  array<string, scalar|null>  $meta
     */
    public static function coupon(ConnectionInterface $db, string $code, array $meta = []): int
    {
        $id = (int) $db->table('wp_posts')->insertGetId([
            'post_title' => $code, 'post_name' => strtolower($code), 'post_type' => 'shop_coupon', 'post_status' => 'publish',
            'post_date_gmt' => now('UTC'), 'post_content' => '', 'post_excerpt' => '',
        ], 'ID');
        $meta += ['discount_type' => 'fixed_cart', 'coupon_amount' => '0', 'usage_count' => '0', 'usage_limit' => '', 'usage_limit_per_user' => '', 'individual_use' => 'no'];
        foreach ($meta as $key => $value) {
            $db->table('wp_postmeta')->insert(['post_id' => $id, 'meta_key' => $key, 'meta_value' => (string) $value]);
        }

        return $id;
    }
}
