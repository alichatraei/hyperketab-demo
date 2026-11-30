<?php

namespace Tests\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An in-memory sqlite 'wordpress' connection with the website tables the app reads/writes
 * (users, usermeta, TeraWallet ledger, products, coupons and terms), for tests.
 */
trait WordPressDatabase
{
    protected function setUpWordPress(): void
    {
        config([
            'database.connections.wordpress' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false],
            'hyperketab.wordpress.connection' => 'wordpress',
            'hyperketab.wordpress.prefix' => 'wp_',
        ]);
        DB::purge('wordpress');
        $s = Schema::connection('wordpress');

        \Database\Seeders\Dev\WordPressSchema::create($s);
    }

    protected function wp(): Connection
    {
        return DB::connection('wordpress');
    }

    /** A WordPress customer; returns its ID. */
    protected function wpUser(array $user = [], array $meta = []): int
    {
        $id = (int) $this->wp()->table('wp_users')->insertGetId($user + [
            'user_login' => 'user'.random_int(1000, 99999),
            'user_email' => 'user'.random_int(1000, 99999).'@example.com',
            'user_pass' => '',
            'display_name' => 'کاربر سایت',
            'user_registered' => now('UTC'),
        ], 'ID');
        foreach ($meta + ['wp_capabilities' => serialize(['customer' => true])] as $k => $v) {
            $this->wp()->table('wp_usermeta')->insert(['user_id' => $id, 'meta_key' => $k, 'meta_value' => $v]);
        }

        return $id;
    }

    /** A TeraWallet ledger row, as the website writes it. */
    protected function walletRow(int $userId, string $type, int $amount, bool $deleted = false): void
    {
        $this->wp()->table('wp_woo_wallet_transactions')->insert([
            'blog_id' => 1, 'user_id' => $userId, 'type' => $type, 'category' => 'other', 'amount' => $amount,
            'currency' => 'IRT', 'details' => 'website', 'deleted' => $deleted, 'date' => now('Asia/Tehran')->format('Y-m-d H:i:s'), 'created_by' => 1,
        ]);
    }

    /** A WooCommerce coupon on the website (shop_coupon post + postmeta); returns its post ID. */
    protected function wpCoupon(string $code, array $meta = []): int
    {
        return \Database\Seeders\Dev\WordPressSchema::coupon($this->wp(), $code, $meta);
    }

    /** A coupon's postmeta values for one key (e.g. usage_count, _used_by). */
    protected function couponMeta(int $couponId, string $key): array
    {
        return $this->wp()->table('wp_postmeta')->where('post_id', $couponId)->where('meta_key', $key)->orderBy('meta_id')->pluck('meta_value')->map(fn ($v) => (string) $v)->all();
    }

    protected function usermeta(int $userId, string $key): ?string
    {
        return $this->wp()->table('wp_usermeta')->where('user_id', $userId)->where('meta_key', $key)->value('meta_value');
    }
}
