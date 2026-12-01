<?php

namespace App\Services\WooCommerce;

use App\Models\Order;
use App\Models\ShippingMethod;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * WooCommerce REST API v3 on the website (consumer key/secret from .env).
 * With hyperketab.woocommerce.fake = true nothing is sent: calls are logged and fake ids returned.
 */
class Client
{
    public const PACKAGING_FEE = 'هزینه چاپ و بسته‌بندی';

    /** Demo coupons used while fake (same as the app's mock COUPONS). */
    private const FAKE_COUPONS = [
        ['id' => 1, 'code' => 'hyper10', 'discount_type' => 'percent', 'amount' => '10', 'description' => '۱۰٪ تخفیف همه کتاب‌ها', 'minimum_amount' => '0', 'meta_data' => [['key' => 'hk_max', 'value' => '50000']], 'date_expires_gmt' => null, 'usage_limit' => null, 'usage_count' => 0, 'status' => 'publish'],
        ['id' => 2, 'code' => 'audio20', 'discount_type' => 'percent', 'amount' => '20', 'description' => '۲۰٪ تخفیف کتاب‌های صوتی', 'minimum_amount' => '0', 'meta_data' => [['key' => 'hk_format', 'value' => 'audio']], 'date_expires_gmt' => null, 'usage_limit' => null, 'usage_count' => 0, 'status' => 'publish'],
        ['id' => 3, 'code' => 'welcome', 'discount_type' => 'fixed_cart', 'amount' => '25000', 'description' => '۲۵ هزار تومان هدیه خرید اول', 'minimum_amount' => '100000', 'meta_data' => [], 'date_expires_gmt' => null, 'usage_limit' => null, 'usage_count' => 0, 'status' => 'publish'],
    ];

    public function fake(): bool
    {
        return (bool) config('hyperketab.woocommerce.fake');
    }

    private function http(): PendingRequest
    {
        $key = (string) config('hyperketab.woocommerce.key');
        $secret = (string) config('hyperketab.woocommerce.secret');
        if ($key === '' || $secret === '') {
            throw new RuntimeException('WooCommerce REST keys (WC_CONSUMER_KEY / WC_CONSUMER_SECRET) are not set.');
        }
        $req = Http::baseUrl(rtrim((string) config('hyperketab.wordpress.url'), '/').'/wp-json/wc/v3/')
            ->acceptJson()->asJson()
            ->timeout((int) config('hyperketab.woocommerce.timeout', 20));

        return config('hyperketab.woocommerce.auth') === 'query'
            ? $req->withQueryParameters(['consumer_key' => $key, 'consumer_secret' => $secret])
            : $req->withBasicAuth($key, $secret);
    }

    private function send(string $method, string $path, array $data = []): mixed
    {
        try {
            $http = $this->http();
            $res = match ($method) {
                'GET' => $http->get($path, $data),
                'PUT' => $http->put($path, $data),
                default => $http->post($path, $data),
            };
            $res->throw();
        } catch (RequestException $e) {
            $msg = $e->response->json('message') ?: $e->getMessage();
            throw new RuntimeException("WooCommerce {$method} {$path} failed: {$msg}", $e->response->status(), $e);
        }

        return $res->json();
    }

    /**
     * Read-only connection check for `hk:doctor`: can the keys read products, coupons and customers?
     *
     * @return array<string, array{ok:bool, status:int, total:?int, message:string}>
     */
    public function ping(): array
    {
        $out = [];
        foreach (['products', 'coupons', 'customers'] as $what) {
            try {
                $res = $this->http()->get($what, ['per_page' => 1]);
                $out[$what] = [
                    'ok' => $res->successful(),
                    'status' => $res->status(),
                    'total' => $res->header('X-WP-Total') !== '' ? (int) $res->header('X-WP-Total') : null,
                    'message' => $res->successful() ? '' : (string) ($res->json('message') ?: mb_substr($res->body(), 0, 160)),
                ];
            } catch (\Throwable $e) {
                $out[$what] = ['ok' => false, 'status' => 0, 'total' => null, 'message' => $e->getMessage()];
            }
        }

        return $out;
    }

    /** POST /customers → WordPress user id. */
    public function createCustomer(string $email, ?string $firstName, ?string $phone, string $password, ?string $username = null): int
    {
        $payload = array_filter([
            'email' => $email,
            'first_name' => $firstName,
            'username' => $username,
            'password' => $password,
            'billing' => array_filter(['first_name' => $firstName, 'phone' => $phone, 'email' => $email]),
            'meta_data' => $phone ? [['key' => 'dina_user_mobile', 'value' => $phone]] : null,
        ], fn ($v) => $v !== null && $v !== []);

        if ($this->fake()) {
            Log::info('[woocommerce:fake] create customer', ['email' => $email, 'phone' => $phone]);

            return random_int(900000, 999999);
        }

        return (int) $this->send('POST', 'customers', $payload)['id'];
    }

    /** PUT /customers/{id} (name / e-mail edits from the app). */
    public function updateCustomer(int $id, array $data): void
    {
        if ($this->fake()) {
            Log::info('[woocommerce:fake] update customer', ['id' => $id] + $data);

            return;
        }
        $this->send('PUT', "customers/{$id}", $data);
    }

    /**
     * A coupon by code, or null when it does not exist / is not published.
     *
     * @return array<string, mixed>|null raw WooCommerce coupon
     */
    public function findCoupon(string $code): ?array
    {
        $code = strtolower(trim($code));
        if ($code === '') {
            return null;
        }
        if ($this->fake()) {
            return collect(self::FAKE_COUPONS)->firstWhere('code', $code);
        }
        $rows = $this->send('GET', 'coupons', ['code' => $code, 'per_page' => 5]);
        $row = collect(is_array($rows) ? $rows : [])->first(fn ($c) => strtolower((string) ($c['code'] ?? '')) === $code);

        return $row && ($row['status'] ?? 'publish') === 'publish' ? $row : null;
    }

    /** The WooCommerce order payload for a paid app order (also used by tests). */
    public function orderPayload(Order $order): array
    {
        $customer = $order->customer;
        $address = $order->address ?? [];
        $items = collect($order->items);
        $lineItems = [];
        $fees = [];
        foreach ($items as $it) {
            $total = (string) ($it['price'] * $it['qty']);
            if (! empty($it['wc_product_id'])) {
                $lineItems[] = ['product_id' => (int) $it['wc_product_id'], 'quantity' => (int) $it['qty'], 'subtotal' => $total, 'total' => $total];
            } else {
                $label = ['ebook' => 'کتاب الکترونیک', 'audio' => 'کتاب صوتی', 'print' => 'کتاب چاپی'][$it['format']] ?? $it['format'];
                $fees[] = ['name' => "{$it['title']} ({$label})".($it['qty'] > 1 ? " × {$it['qty']}" : ''), 'total' => $total, 'tax_status' => 'none'];
            }
        }
        if ($order->packaging > 0) {
            $fees[] = ['name' => self::PACKAGING_FEE, 'total' => (string) $order->packaging, 'tax_status' => 'none'];
        }
        if ($order->coupon_off > 0) {
            // the discount was computed by the app backend; a negative fee keeps Woo's totals identical
            $fees[] = ['name' => 'کد تخفیف '.$order->coupon, 'total' => (string) -$order->coupon_off, 'tax_status' => 'none'];
        }
        $hasPrint = $items->contains(fn ($i) => $i['format'] === 'print');
        $email = $customer->email ?: null;
        $person = array_filter([
            'first_name' => $address['receiver'] ?? $customer->name,
            'phone' => $address['phone'] ?? $customer->phone,
            'address_1' => trim(($address['line'] ?? '').(! empty($address['plaque']) ? ' پلاک '.$address['plaque'] : '').(! empty($address['unit']) ? ' واحد '.$address['unit'] : '')) ?: null,
            'city' => $address['city'] ?? null,
            'state' => $address['province'] ?? null,
            'postcode' => $address['postal'] ?? null,
            'country' => $hasPrint ? 'IR' : null,
        ]);

        return array_filter([
            'customer_id' => (int) $customer->wp_user_id,
            'status' => $hasPrint ? 'processing' : 'completed',
            'set_paid' => true,
            'payment_method' => $order->pay_method === 'wallet' ? 'wallet' : 'zibal',
            'payment_method_title' => $order->pay_method === 'wallet' ? 'کیف پول' : 'درگاه زیبال',
            'transaction_id' => (string) ($order->payments()->where('status', 'paid')->value('ref_number') ?? ''),
            'created_via' => 'hyperketab-app',
            'billing' => $person + array_filter(['email' => $email]),
            'shipping' => $hasPrint ? $person : null,
            'line_items' => $lineItems,
            'fee_lines' => $fees,
            'shipping_lines' => $hasPrint ? [[
                'method_id' => 'flat_rate',
                'method_title' => ($order->ship_method ? (ShippingMethod::where('key', $order->ship_method)->value('title') ?? $order->ship_method) : 'ارسال').($order->free_shipping ? ' (رایگان)' : ''),
                'total' => (string) $order->shipping,
            ]] : null,
            'meta_data' => [
                ['key' => '_hk_order_number', 'value' => $order->number],
                ['key' => '_hk_source', 'value' => 'app'],
            ],
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** POST /orders (paid) → WooCommerce order id. */
    public function createOrder(Order $order): int
    {
        $payload = $this->orderPayload($order);
        if ($this->fake()) {
            Log::info('[woocommerce:fake] create order', ['number' => $order->number, 'total' => $order->total]);

            return random_int(100000, 199999);
        }

        return (int) $this->send('POST', 'orders', $payload)['id'];
    }
}
