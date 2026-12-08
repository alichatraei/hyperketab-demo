<?php

namespace App\Services\Campaigns;

use App\Filament\Support\Fa;
use App\Models\Book;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Entitlement;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who a campaign goes to: a segment of app customers (people who signed in to the app at least once).
 * segment_params: book_id | category_id | hours | days | customer_id, depending on the segment.
 */
class Audience
{
    public const SEGMENTS = [
        'all' => 'همه مشتریان اپ',
        'book_buyers' => 'خریداران یک کتاب',
        'category_buyers' => 'خریداران کتاب‌های یک دسته',
        'cart' => 'سبد خرید پر، بدون خرید',
        'inactive' => 'مدتی به اپ سر نزده‌اند',
        'customer' => 'یک مشتری (برای آزمایش)',
    ];

    /** orders that were paid (an app purchase) */
    public const PAID = ['paid', 'processing', 'shipped', 'delivered'];

    public function query(string $segment, array $params = []): Builder
    {
        $q = Customer::query();

        return match ($segment) {
            'all' => $q,
            'book_buyers' => $q->whereIn('id', $this->buyers([(int) ($params['book_id'] ?? 0)])),
            'category_buyers' => $q->whereIn('id', $this->buyers(Book::query()->where('category_id', (int) ($params['category_id'] ?? 0))->pluck('id')->all())),
            // the app sends its cart (PUT /me/cart); cart_updated_at = the last change, so "N hours untouched"
            'cart' => $q->whereNotNull('cart_items')->whereNotNull('cart_updated_at')
                ->where('cart_updated_at', '<=', now()->subHours(max(0, (int) ($params['hours'] ?? 24)))),
            // last request to the API (TouchLastActive), else the last sign-in, else when the account was linked
            'inactive' => $q->whereRaw('COALESCE(last_active_at, last_login_at, created_at) < ?',
                [now()->subDays(max(1, (int) ($params['days'] ?? 30)))->toDateTimeString()]),
            'customer' => $q->whereKey((int) ($params['customer_id'] ?? 0)),
            default => $q->whereRaw('1 = 0'),
        };
    }

    /**
     * @return array{customers: int, push: int, phones: int} customers in the segment, those with notifications on
     *                                                       in at least one app, and distinct mobile numbers
     */
    public function summary(string $segment, array $params = []): array
    {
        $q = $this->query($segment, $params);

        return [
            'customers' => (clone $q)->count(),
            'push' => (clone $q)->whereHas('pushTokens')->count(),
            'phones' => (clone $q)->whereNotNull('phone')->where('phone', 'like', '09%')->distinct()->count('phone'),
        ];
    }

    /** «خریداران «بوف کور»» — for the campaign list */
    public static function describe(?string $segment, ?array $params): string
    {
        $params ??= [];
        $label = self::SEGMENTS[$segment] ?? (string) $segment;

        return match ($segment) {
            'book_buyers' => 'خریداران «'.(Book::query()->whereKey((int) ($params['book_id'] ?? 0))->value('title') ?? 'کتاب حذف‌شده').'»',
            'category_buyers' => 'خریداران دسته «'.(Category::query()->whereKey((int) ($params['category_id'] ?? 0))->value('name') ?? 'حذف‌شده').'»',
            'cart' => 'سبد خرید پر'.((int) ($params['hours'] ?? 24) > 0 ? '، دست‌نخورده از '.Fa::digits((int) ($params['hours'] ?? 24)).' ساعت پیش' : ''),
            'inactive' => Fa::digits(max(1, (int) ($params['days'] ?? 30))).' روز یا بیشتر به اپ سر نزده‌اند',
            'customer' => 'فقط '.self::customerLabel((int) ($params['customer_id'] ?? 0)),
            default => $label,
        };
    }

    public static function customerLabel(int $id): string
    {
        $c = Customer::query()->find($id, ['id', 'name', 'phone']);

        return $c ? trim(($c->name ?: 'بی‌نام').' · '.Fa::digits((string) $c->phone), ' ·') : 'مشتری حذف‌شده';
    }

    /**
     * Customers who bought one of these books in the app: their ebook/audio entitlements, and paid orders (print
     * copies too). Orders keep their lines as JSON, so they are read in pages.
     *
     * @param  list<int>  $bookIds
     * @return list<int>
     */
    private function buyers(array $bookIds): array
    {
        $bookIds = array_values(array_filter($bookIds));
        if (! $bookIds) {
            return [];
        }
        $wanted = array_flip($bookIds);
        $ids = Entitlement::query()->whereIn('book_id', $bookIds)->distinct()->pluck('customer_id')->all();
        Order::query()->whereIn('status', self::PAID)->select(['id', 'customer_id', 'items'])
            ->lazyById(500)
            ->each(function (Order $o) use (&$ids, $wanted) {
                foreach ((array) $o->items as $line) {
                    if (isset($wanted[(int) ($line['book_id'] ?? 0)])) {
                        $ids[] = $o->customer_id;

                        return;
                    }
                }
            });

        return array_values(array_unique(array_map('intval', $ids)));
    }
}
