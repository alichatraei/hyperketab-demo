<?php

namespace App\Services\Wallet;

use App\Contracts\WalletGateway;
use App\Exceptions\InsufficientBalance;
use App\Services\WordPress\UserDirectory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * TeraWallet REST API on the website (WooCommerce consumer key/secret):
 *   GET  wp-json/wc/v3/wallet/balance?email=      → {"balance": "…", "currency": "IRT"} or a bare number
 *   GET  wp-json/wc/v3/wallet?email=&per_page=    → transactions
 *   POST wp-json/wc/v3/wallet {email,type,amount,note} → {"response":"success","id":…}
 * Users are addressed by their current website e-mail, read by WordPress ID (phone-only app signups have their
 * placeholder e-mail on the site).
 */
class TeraWalletApi implements WalletGateway
{
    public function __construct(private readonly UserDirectory $users) {}

    private function http(): PendingRequest
    {
        $key = (string) config('hyperketab.woocommerce.key');
        $secret = (string) config('hyperketab.woocommerce.secret');
        if ($key === '' || $secret === '') {
            throw new RuntimeException('WooCommerce REST keys (WC_CONSUMER_KEY / WC_CONSUMER_SECRET) are not set.');
        }
        $req = Http::baseUrl(rtrim((string) config('hyperketab.wordpress.url'), '/').'/wp-json/wc/v3/')
            ->acceptJson()->timeout((int) config('hyperketab.woocommerce.timeout', 20));

        return config('hyperketab.woocommerce.auth') === 'query'
            ? $req->withQueryParameters(['consumer_key' => $key, 'consumer_secret' => $secret])
            : $req->withBasicAuth($key, $secret);
    }

    /**
     * The user's current e-mail on the website, looked up by WordPress ID on every call: TeraWallet's API addresses
     * wallets by e-mail, and the copy the app cached at sign-in may be stale (changed on the site, or reused).
     */
    private function email(int $wpUserId): string
    {
        $email = $this->users->find($wpUserId)['email'] ?? null;
        if (! $email) {
            throw new RuntimeException("No e-mail for WordPress user {$wpUserId}; TeraWallet API needs one.");
        }

        return $email;
    }

    public function balance(int $wpUserId): int
    {
        $res = $this->http()->get('wallet/balance', ['email' => $this->email($wpUserId)])->throw();
        $data = $res->json();
        if (is_array($data)) {
            $value = $data['balance'] ?? $data['data']['balance'] ?? 0;
        } else {
            $value = $data ?? trim($res->body(), "\" \n");
        }

        return (int) floor((float) preg_replace('/[^\d.\-]/', '', (string) $value) + 1e-6);
    }

    public function transactions(int $wpUserId, int $limit = 50): array
    {
        $rows = $this->http()->get('wallet', ['email' => $this->email($wpUserId), 'per_page' => $limit])->throw()->json();
        $tz = config('hyperketab.wordpress.timezone');

        return collect(is_array($rows) ? $rows : [])
            ->filter(fn ($r) => is_array($r) && empty($r['deleted']))
            ->map(fn ($r) => [
                'id' => (string) ($r['transaction_id'] ?? $r['id'] ?? ''),
                'type' => ($r['type'] ?? '') === 'credit' ? 'credit' : 'debit',
                'amount' => (int) round((float) ($r['amount'] ?? 0)),
                'note' => trim(html_entity_decode(strip_tags((string) ($r['details'] ?? $r['note'] ?? '')))),
                'date' => isset($r['date']) ? Carbon::parse($r['date'], $tz)->toIso8601String() : now()->toIso8601String(),
            ])
            ->sortByDesc(fn ($r) => (int) $r['id'])
            ->take($limit)->values()->all();
    }

    public function credit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        return $this->record($wpUserId, 'credit', $amount, $note);
    }

    public function debit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        $balance = $this->balance($wpUserId);
        if ($balance <= 0 || $amount > $balance) {
            throw new InsufficientBalance($balance, $amount);
        }

        return $this->record($wpUserId, 'debit', $amount, $note);
    }

    /** Searched in the user's last 100 transactions (the API has no note search). */
    public function findByMarker(int $wpUserId, string $marker): ?string
    {
        foreach ($this->transactions($wpUserId, 100) as $t) {
            if ($t['id'] !== '' && str_contains($t['note'], $marker)) {
                return $t['id'];
            }
        }

        return null;
    }

    private function record(int $wpUserId, string $type, int $amount, string $note): string
    {
        $res = $this->http()->asJson()->post('wallet', [
            'email' => $this->email($wpUserId), 'type' => $type, 'amount' => $amount, 'note' => $note,
        ])->throw();
        $data = $res->json();
        $id = is_array($data) ? ($data['id'] ?? $data['transaction_id'] ?? null) : $data;
        if (! $id || (is_array($data) && ($data['response'] ?? 'success') !== 'success')) {
            if ($type === 'debit') {
                throw new InsufficientBalance($this->balance($wpUserId), $amount);
            }
            throw new RuntimeException('TeraWallet did not record the transaction: '.$res->body());
        }

        return (string) $id;
    }
}
