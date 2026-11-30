<?php

namespace App\Services\WordPress;

use App\Support\DisplayName;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The website's WooCommerce product reviews, read-only: approved comments of type 'review' on the product post
 * (wp_comments) with their stars in commentmeta 'rating'. Replies and reviews without stars are left out.
 * Reviewer names are shortened (App\Support\DisplayName); e-mails are never read. Cached for 5 minutes per product.
 */
class ProductReviews
{
    public const CACHE_TTL = 300;

    private function db(): ConnectionInterface
    {
        return DB::connection(config('hyperketab.wordpress.connection'));
    }

    private function t(string $table): string
    {
        return config('hyperketab.wordpress.prefix').$table;
    }

    /**
     * The newest $limit reviews of a product + the totals of all its approved reviews.
     *
     * @return array{items: list<array{id: string, name: string, stars: int, text: string, at: int, mine: bool}>, sum: int, count: int}
     */
    public function forProduct(int $productId, int $limit = 30): array
    {
        return Cache::remember("hk:wc-reviews:{$productId}:{$limit}", self::CACHE_TTL, fn (): array => $this->load($productId, $limit));
    }

    public static function forget(int $productId, int $limit = 30): void
    {
        Cache::forget("hk:wc-reviews:{$productId}:{$limit}");
    }

    private function load(int $productId, int $limit): array
    {
        $sum = 0;
        $count = 0;
        foreach ($this->approved($productId)->groupBy('r.meta_value')->selectRaw('r.meta_value as stars, COUNT(*) as n')->get() as $row) {
            $sum += (int) $row->stars * (int) $row->n;
            $count += (int) $row->n;
        }
        if ($count === 0) {
            return ['items' => [], 'sum' => 0, 'count' => 0];
        }

        $rows = $this->approved($productId)
            ->orderByDesc('c.comment_date_gmt')->orderByDesc('c.comment_ID')->limit($limit)
            ->get(['c.comment_ID', 'c.comment_author', 'c.comment_content', 'c.comment_date', 'c.comment_date_gmt', 'c.user_id', 'r.meta_value as stars']);

        // signed-in reviewers: their first/last name from the profile (comment_author is often the login, a phone or an e-mail)
        $names = [];
        $userIds = $rows->pluck('user_id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        if ($userIds) {
            $meta = $this->db()->table($this->t('usermeta'))->whereIn('user_id', $userIds)->whereIn('meta_key', ['first_name', 'last_name'])
                ->get(['user_id', 'meta_key', 'meta_value']);
            foreach ($meta->groupBy('user_id') as $uid => $m) {
                $kv = $m->pluck('meta_value', 'meta_key');
                $names[(int) $uid] = trim(($kv['first_name'] ?? '').' '.($kv['last_name'] ?? ''));
            }
        }

        $items = $rows->map(fn ($r): array => [
            'id' => 'w-'.$r->comment_ID,
            'name' => DisplayName::short(($names[(int) $r->user_id] ?? '') ?: (string) $r->comment_author),
            'stars' => (int) $r->stars,
            'text' => trim(html_entity_decode(strip_tags((string) $r->comment_content), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            'at' => $this->timestampMs($r->comment_date_gmt, $r->comment_date),
            'mine' => false,
        ])->values()->all();

        return ['items' => $items, 'sum' => $sum, 'count' => $count];
    }

    private function approved(int $productId): Builder
    {
        return $this->db()->table($this->t('comments').' as c')
            ->join($this->t('commentmeta').' as r', function ($join) {
                $join->on('r.comment_id', '=', 'c.comment_ID')->where('r.meta_key', '=', 'rating');
            })
            ->where('c.comment_post_ID', $productId)
            ->where('c.comment_type', 'review')
            ->where('c.comment_approved', '1')
            ->where('c.comment_parent', 0)
            ->whereIn('r.meta_value', ['1', '2', '3', '4', '5']);
    }

    /** comment_date_gmt in ms; very old/imported comments may only have the local comment_date. */
    private function timestampMs(?string $gmt, ?string $local): int
    {
        if ($gmt && ! str_starts_with($gmt, '0000')) {
            return Carbon::parse($gmt, 'UTC')->getTimestampMs();
        }
        if ($local && ! str_starts_with($local, '0000')) {
            return Carbon::parse($local, config('hyperketab.wordpress.timezone'))->getTimestampMs();
        }

        return 0;
    }
}
