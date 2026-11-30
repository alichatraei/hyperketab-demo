<?php

namespace App\Services\WordPress;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * WooCommerce coupon usage on the website database (shop_coupon posts + postmeta). App orders reach WooCommerce
 * with the coupon as a fee line, so WooCommerce never counts them itself; this writes exactly what WooCommerce
 * writes when an order with a coupon is paid: `usage_count` + 1 and one `_used_by` row (user id, or the
 * lower-cased e-mail for guests).
 */
class CouponUsage
{
    private function db(): ConnectionInterface
    {
        return DB::connection(config('hyperketab.wordpress.connection'));
    }

    private function t(string $table): string
    {
        return config('hyperketab.wordpress.prefix').$table;
    }

    /** The published shop_coupon post of a code (post_title, case-insensitive like WooCommerce; newest wins). */
    public function couponId(string $code): ?int
    {
        $code = mb_strtolower(trim($code));
        if ($code === '') {
            return null;
        }
        $id = $this->db()->table($this->t('posts'))
            ->where('post_type', 'shop_coupon')
            ->where('post_status', 'publish')
            ->whereRaw('LOWER(post_title) = ?', [$code])
            ->orderByDesc('ID')
            ->value('ID');

        return $id ? (int) $id : null;
    }

    /** How often this customer used the coupon on the website: `_used_by` rows with their user id or e-mail. */
    public function usesBy(int $couponId, ?int $wpUserId, ?string $email): int
    {
        $values = self::usedByValues($wpUserId, $email);
        if ($values === []) {
            return 0;
        }

        return $this->db()->table($this->t('postmeta'))
            ->where('post_id', $couponId)
            ->where('meta_key', '_used_by')
            ->whereIn('meta_value', $values)
            ->count();
    }

    /**
     * Counts one use of the coupon, in one transaction. Returns false when the coupon does not exist (any more)
     * on the website; database errors (e.g. a read-only user) are thrown.
     */
    public function record(string $code, ?int $wpUserId, ?string $email): bool
    {
        $id = $this->couponId($code);
        if (! $id) {
            return false;
        }
        $usedBy = $wpUserId ? (string) $wpUserId : mb_strtolower(trim((string) $email));
        $db = $this->db();
        $db->transaction(function () use ($db, $id, $usedBy) {
            $meta = $this->t('postmeta');
            $updated = $db->table($meta)->where('post_id', $id)->where('meta_key', 'usage_count')
                ->update(['meta_value' => $db->raw('meta_value + 1')]);
            if ($updated === 0) {
                $db->table($meta)->insert(['post_id' => $id, 'meta_key' => 'usage_count', 'meta_value' => '1']);
            }
            if ($usedBy !== '') {
                $db->table($meta)->insert(['post_id' => $id, 'meta_key' => '_used_by', 'meta_value' => $usedBy]);
            }
        });

        return true;
    }

    /** @return list<string> the `_used_by` values that mean this customer (WooCommerce stores either) */
    public static function usedByValues(?int $wpUserId, ?string $email): array
    {
        return array_values(array_filter([
            $wpUserId ? (string) $wpUserId : null,
            $email ? mb_strtolower(trim($email)) : null,
        ]));
    }
}
