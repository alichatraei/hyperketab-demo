<?php

namespace App\Filament\Admin\Resources\Customers;

use App\Contracts\WalletGateway;
use App\Models\Customer;
use Throwable;

/**
 * Wallet balance + latest transactions of a customer, read from the website's TeraWallet through
 * WalletGateway. Read once per request; if the website is unreachable the panel shows a friendly message.
 */
final class CustomerWallet
{
    /**
     * @param  list<array{id:string, type:string, amount:int, note:string, date:string}>  $transactions
     */
    private function __construct(
        public readonly bool $ok,
        public readonly ?int $balance = null,
        public readonly array $transactions = [],
        public readonly ?string $error = null,
    ) {}

    /** memoised on the current request (the infolist asks several times while rendering) */
    public static function for(Customer $customer, int $limit = 20): self
    {
        $attributes = request()->attributes;
        $key = self::key($customer);
        if (! $attributes->has($key)) {
            $attributes->set($key, self::load((int) $customer->wp_user_id, $limit));
        }

        return $attributes->get($key);
    }

    public static function forget(Customer $customer): void
    {
        request()->attributes->remove(self::key($customer));
    }

    private static function key(Customer $customer): string
    {
        return 'hk.wallet.'.$customer->wp_user_id;
    }

    private static function load(int $wpUserId, int $limit): self
    {
        try {
            $wallet = app(WalletGateway::class);

            return new self(true, $wallet->balance($wpUserId), $wallet->transactions($wpUserId, $limit));
        } catch (Throwable $e) {
            report($e);

            return new self(false, error: 'ارتباط با کیف پول سایت برقرار نشد؛ کمی بعد دوباره تلاش کنید.');
        }
    }
}
