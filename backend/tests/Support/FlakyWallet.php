<?php

namespace Tests\Support;

use App\Contracts\WalletGateway;
use RuntimeException;

/**
 * A wallet whose next credit/debit calls fail like a timeout. With $landBeforeFailing the money moves first and
 * only the answer is lost (the dangerous case); without it nothing happens. $failLookups makes findByMarker fail too.
 * $credits / $debits count the transactions that really landed.
 */
class FlakyWallet implements WalletGateway
{
    public int $credits = 0;

    public int $debits = 0;

    public function __construct(
        private readonly WalletGateway $inner,
        public int $failCredits = 0,
        public int $failDebits = 0,
        public bool $landBeforeFailing = true,
        public int $failLookups = 0,
    ) {}

    public function balance(int $wpUserId): int
    {
        return $this->inner->balance($wpUserId);
    }

    public function transactions(int $wpUserId, int $limit = 50): array
    {
        return $this->inner->transactions($wpUserId, $limit);
    }

    public function credit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        if ($this->failCredits > 0) {
            $this->failCredits--;
            if ($this->landBeforeFailing) {
                $this->inner->credit($wpUserId, $amount, $note, $category);
                $this->credits++;
            }
            throw new RuntimeException('cURL error 28: Operation timed out');
        }
        $id = $this->inner->credit($wpUserId, $amount, $note, $category);
        $this->credits++;

        return $id;
    }

    public function debit(int $wpUserId, int $amount, string $note, string $category = 'other'): string
    {
        if ($this->failDebits > 0) {
            $this->failDebits--;
            if ($this->landBeforeFailing) {
                $this->inner->debit($wpUserId, $amount, $note, $category);
                $this->debits++;
            }
            throw new RuntimeException('cURL error 28: Operation timed out');
        }
        $id = $this->inner->debit($wpUserId, $amount, $note, $category);
        $this->debits++;

        return $id;
    }

    public function findByMarker(int $wpUserId, string $marker): ?string
    {
        if ($this->failLookups > 0) {
            $this->failLookups--;
            throw new RuntimeException('cURL error 28: Operation timed out');
        }

        return $this->inner->findByMarker($wpUserId, $marker);
    }
}
