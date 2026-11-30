<?php

namespace App\Services\Wallet;

use App\Contracts\WalletGateway;
use App\Exceptions\InsufficientBalance;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Development/test wallet kept in the cache store. Never use in production. */
class FakeWallet implements WalletGateway
{
    private function key(int $wpUserId): string
    {
        return "fake-wallet:{$wpUserId}";
    }

    private function rows(int $wpUserId): array
    {
        return Cache::get($this->key($wpUserId), []);
    }

    public function balance(int $wpUserId): int
    {
        return array_sum(array_map(fn ($r) => $r['type'] === 'credit' ? $r['amount'] : -$r['amount'], $this->rows($wpUserId)));
    }

    public function transactions(int $wpUserId, int $limit = 50): array
    {
        return array_slice(array_reverse($this->rows($wpUserId)), 0, $limit);
    }

    public function credit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        return $this->add($wpUserId, 'credit', $amount, $note);
    }

    public function debit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        $balance = $this->balance($wpUserId);
        if ($balance < $amount) {
            throw new InsufficientBalance($balance, $amount);
        }

        return $this->add($wpUserId, 'debit', $amount, $note);
    }

    public function findByMarker(int $wpUserId, string $marker): ?string
    {
        foreach (array_reverse($this->rows($wpUserId)) as $r) {
            if (str_contains((string) $r['note'], $marker)) {
                return (string) $r['id'];
            }
        }

        return null;
    }

    private function add(int $wpUserId, string $type, int $amount, string $note): string
    {
        $rows = $this->rows($wpUserId);
        $id = (string) Str::ulid();
        $rows[] = ['id' => $id, 'type' => $type, 'amount' => $amount, 'note' => $note, 'date' => now()->toIso8601String()];
        Cache::forever($this->key($wpUserId), $rows);

        return $id;
    }
}
