<?php

namespace App\Services\Wallet;

use App\Contracts\WalletGateway;
use App\Exceptions\InsufficientBalance;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * TeraWallet, read and written directly in the website database (wp_woo_wallet_transactions).
 *
 * Mirrors TeraWallet's own recode_transaction(): balance = SUM(credit) − SUM(debit) of rows with deleted = 0;
 * a row stores blog_id, user_id, type, category, amount, original_amount/currency/rate, mode, currency,
 * details, date (site-local current_time('mysql')) and created_by; afterwards usermeta
 * _current_woo_wallet_balance holds the new balance. Writes take TeraWallet's MySQL GET_LOCK
 * ("woo_wallet_lock_user_{id}") so the website and the app never interleave, plus a transaction with
 * SELECT … FOR UPDATE on the user's rows.
 */
class TeraWalletDb implements WalletGateway
{
    public const BALANCE_META = '_current_woo_wallet_balance';

    private function db(): ConnectionInterface
    {
        return DB::connection(config('hyperketab.wordpress.connection'));
    }

    private function t(string $table): string
    {
        return config('hyperketab.wordpress.prefix').$table;
    }

    public function balance(int $wpUserId): int
    {
        return $this->sum($this->db(), $wpUserId);
    }

    public function transactions(int $wpUserId, int $limit = 50): array
    {
        $tz = config('hyperketab.wordpress.timezone');

        return $this->db()->table($this->t('woo_wallet_transactions'))
            ->where('user_id', $wpUserId)->where('deleted', 0)
            ->orderByDesc('transaction_id')->limit($limit)
            ->get(['transaction_id', 'type', 'amount', 'details', 'date'])
            ->map(fn ($r) => [
                'id' => (string) $r->transaction_id,
                'type' => $r->type === 'credit' ? 'credit' : 'debit',
                'amount' => (int) round((float) $r->amount),
                'note' => trim(html_entity_decode(strip_tags((string) $r->details))),
                'date' => Carbon::parse($r->date, $tz)->toIso8601String(),
            ])->all();
    }

    public function credit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        return $this->record($wpUserId, 'credit', $amount, $note, $category);
    }

    public function debit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        return $this->record($wpUserId, 'debit', $amount, $note, $category);
    }

    public function findByMarker(int $wpUserId, string $marker): ?string
    {
        // '!' as the LIKE escape character: the same on MySQL and sqlite (a backslash is not)
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $marker).'%';
        $id = $this->db()->table($this->t('woo_wallet_transactions'))
            ->where('user_id', $wpUserId)->where('deleted', 0)
            ->whereRaw("details LIKE ? ESCAPE '!'", [$like])
            ->orderByDesc('transaction_id')
            ->value('transaction_id');

        return $id !== null ? (string) $id : null;
    }

    private function sum(ConnectionInterface $db, int $wpUserId): int
    {
        $raw = $db->table($this->t('woo_wallet_transactions'))
            ->where('user_id', $wpUserId)->where('deleted', 0)
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS balance")
            ->value('balance');

        // TeraWallet floors to the store's price decimals (0 for toman)
        return (int) floor((float) $raw + 1e-6);
    }

    private function record(int $wpUserId, string $type, int $amount, string $note, string $category): string
    {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Wallet amount must be positive.');
        }
        $db = $this->db();
        $mysql = in_array($db->getDriverName(), ['mysql', 'mariadb'], true);
        $lock = 'woo_wallet_lock_user_'.$wpUserId;
        if ($mysql) {
            $got = $db->selectOne('SELECT GET_LOCK(?, ?) AS l', [$lock, (int) config('hyperketab.wallet.lock_timeout', 10)]);
            if (! $got || ! (int) $got->l) {
                throw new RuntimeException('کیف پول در حال به‌روزرسانی است. چند لحظه بعد دوباره تلاش کنید.');
            }
        }

        try {
            return $db->transaction(function () use ($db, $wpUserId, $type, $amount, $note, $category) {
                $user = $db->table($this->t('users'))->where('ID', $wpUserId)->lockForUpdate()->first(['ID']);
                if (! $user) {
                    throw new RuntimeException("WordPress user {$wpUserId} not found.");
                }
                // lock this user's ledger rows until commit
                $db->table($this->t('woo_wallet_transactions'))->where('user_id', $wpUserId)->lockForUpdate()->pluck('transaction_id');

                $balance = $this->sum($db, $wpUserId);
                if ($type === 'debit' && ($balance <= 0 || $amount > $balance)) {
                    throw new InsufficientBalance($balance, $amount);
                }
                $currency = config('hyperketab.wallet.currency', 'IRT');
                $id = $db->table($this->t('woo_wallet_transactions'))->insertGetId([
                    'blog_id' => (int) config('hyperketab.wallet.blog_id', 1),
                    'user_id' => $wpUserId,
                    'type' => $type,
                    'category' => $category,
                    'amount' => $amount,
                    'original_amount' => $amount,
                    'original_currency' => $currency,
                    'original_rate' => 1,
                    'mode' => 0,
                    'currency' => $currency,
                    'details' => $note,
                    'deleted' => 0,
                    'date' => now(config('hyperketab.wordpress.timezone'))->format('Y-m-d H:i:s'),
                    'created_by' => $wpUserId,
                ], 'transaction_id');

                $new = $type === 'credit' ? $balance + $amount : $balance - $amount;
                $db->table($this->t('usermeta'))->updateOrInsert(
                    ['user_id' => $wpUserId, 'meta_key' => self::BALANCE_META],
                    ['meta_value' => (string) $new],
                );

                return (string) $id;
            });
        } finally {
            if ($mysql) {
                $db->select('SELECT RELEASE_LOCK(?)', [$lock]);
            }
        }
    }
}
