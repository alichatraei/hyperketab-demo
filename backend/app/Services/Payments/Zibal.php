<?php

namespace App\Services\Payments;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Zibal payment gateway (https://help.zibal.ir/IPG/API). Amounts in this app are toman; Zibal takes RIAL (× 10).
 * Merchant "zibal" is Zibal's sandbox.
 */
class Zibal
{
    public const BASE = 'https://gateway.zibal.ir';

    private function merchant(): string
    {
        return (string) config('hyperketab.zibal.merchant', 'zibal');
    }

    public function isSandbox(): bool
    {
        return $this->merchant() === 'zibal';
    }

    /** Opens a payment; returns Zibal's trackId. */
    public function request(int $amountToman, string $callbackUrl, string $orderId, ?string $mobile = null, ?string $description = null): string
    {
        try {
            $res = Http::acceptJson()->asJson()->timeout(20)->post(self::BASE.'/v1/request', array_filter([
                'merchant' => $this->merchant(),
                'amount' => $amountToman * 10,
                'callbackUrl' => $callbackUrl,
                'orderId' => $orderId,
                'mobile' => $mobile,
                'description' => $description,
            ], fn ($v) => $v !== null && $v !== ''));
        } catch (ConnectionException $e) {
            throw new RuntimeException('Zibal is unreachable: '.$e->getMessage(), 0, $e);
        }
        $data = (array) $res->json();
        if (! $res->successful() || (int) ($data['result'] ?? 0) !== 100 || empty($data['trackId'])) {
            throw new RuntimeException('Zibal request failed: '.($data['message'] ?? $res->body()), (int) ($data['result'] ?? 0));
        }

        return (string) $data['trackId'];
    }

    public function startUrl(string $trackId): string
    {
        return self::BASE.'/start/'.$trackId;
    }

    /**
     * Verifies (settles) a payment. result 100 = verified now, 201 = already verified earlier (still paid).
     *
     * @return array{paid:bool, refNumber:?string, cardNumber:?string, amount:?int, result:int, message:string}
     */
    public function verify(string $trackId): array
    {
        try {
            $res = Http::acceptJson()->asJson()->timeout(20)->post(self::BASE.'/v1/verify', [
                'merchant' => $this->merchant(),
                'trackId' => is_numeric($trackId) ? (int) $trackId : $trackId,
            ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Zibal is unreachable: '.$e->getMessage(), 0, $e);
        }
        $data = (array) $res->json();
        $result = (int) ($data['result'] ?? 0);

        return [
            'paid' => in_array($result, [100, 201], true),
            'refNumber' => isset($data['refNumber']) ? (string) $data['refNumber'] : null,
            'cardNumber' => isset($data['cardNumber']) ? (string) $data['cardNumber'] : null,
            'amount' => isset($data['amount']) ? intdiv((int) $data['amount'], 10) : null, // toman
            'result' => $result,
            'message' => (string) ($data['message'] ?? ''),
        ];
    }
}
