<?php

namespace App\Contracts;

/**
 * The single wallet shared by the website and the app: TeraWallet on hyperketab.com.
 * Amounts are toman (the store currency, IRT). Drivers: terawallet_api, terawallet_db, fake
 * (config hyperketab.wallet.driver).
 */
interface WalletGateway
{
    /** Current balance of a WordPress user. */
    public function balance(int $wpUserId): int;

    /**
     * Latest transactions, newest first.
     *
     * @return list<array{id:string, type:'credit'|'debit', amount:int, note:string, date:string}>
     */
    public function transactions(int $wpUserId, int $limit = 50): array;

    /**
     * Add money; returns the transaction id.
     * $category is TeraWallet's transaction category slug ("topup" for gateway top-ups, "other" by default).
     */
    public function credit(int $wpUserId, int $amount, string $note, string $category = 'other'): string;

    /** Take money; returns the transaction id. Throws \App\Exceptions\InsufficientBalance when short. */
    public function debit(int $wpUserId, int $amount, string $note, string $category = 'other'): string;

    /**
     * The id of this user's (non-deleted) transaction whose note contains $marker, or null. The app puts a unique
     * marker in every note it writes ([HK-PAY-{payment id}] for top-ups, [HK-ORD-{order number}] for order debits),
     * so a credit/debit whose answer was lost (timeout, bad response) is found instead of being repeated.
     */
    public function findByMarker(int $wpUserId, string $marker): ?string;
}
