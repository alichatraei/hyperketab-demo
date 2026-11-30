<?php

namespace App\Services;

use App\Http\Resources\ReviewResource;
use App\Models\Book;
use App\Models\Customer;
use App\Models\Review;
use App\Services\WordPress\ProductReviews;
use App\Support\DisplayName;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Book reviews: the app's own (table `reviews`, moderated in the panels) merged with the website's approved
 * WooCommerce product reviews of the book's wc_product_id. books.rating / reviews_count hold the average and count
 * of both, recomputed on moderation and kept in step whenever the list is read.
 */
class ReviewService
{
    public const LIMIT = 30;

    /** paid orders in these states make the customer a buyer of their books */
    public const BOUGHT_STATUSES = ['paid', 'processing', 'shipped', 'delivered'];

    public function __construct(private readonly ProductReviews $website) {}

    /**
     * GET /books/{book}/reviews: newest first (max 30), the viewer's own review (also while pending) first.
     *
     * @return array{summary: array{avg: float, count: int}, items: list<array>}
     */
    public function listing(Book $book, ?Customer $viewer): array
    {
        $own = $viewer
            ? Review::where('book_id', $book->id)->where('customer_id', $viewer->id)->whereIn('status', ['pending', 'approved'])->first()
            : null;
        $app = Review::approved()->where('book_id', $book->id)
            ->when($own, fn ($q) => $q->whereKeyNot($own->id))
            ->latest('created_at')->latest('id')->limit(self::LIMIT)->get();
        $web = $this->websiteReviews($book);

        $items = $app->map(fn (Review $r): array => (new ReviewResource($r))->resolve())
            ->concat($web['items'])
            ->sortByDesc('at')
            ->values();
        if ($own) {
            $items->prepend((new ReviewResource($own))->mine()->resolve());
        }

        $summary = $this->summary($book, $web);
        if ($web['ok']) {
            $this->store($book, $summary);
        }

        return ['summary' => $summary, 'items' => $items->take(self::LIMIT)->values()->all()];
    }

    /** Has the customer bought any edition of the book (a library entitlement or a paid order containing it)? */
    public function canReview(Customer $customer, Book $book): bool
    {
        if ($customer->entitlements()->where('book_id', $book->id)->exists()) {
            return true;
        }

        return $customer->orders()->whereNotNull('paid_at')->whereIn('status', self::BOUGHT_STATUSES)->get(['items'])
            ->contains(fn ($order) => collect($order->items)->contains(fn ($it) => (int) ($it['book_id'] ?? 0) === $book->id));
    }

    /** One review per customer and book: writing again replaces it, dates it now and sends it back to moderation. */
    public function submit(Book $book, Customer $customer, int $stars, string $text, bool $retry = true): Review
    {
        $review = Review::firstOrNew(['book_id' => $book->id, 'customer_id' => $customer->id]);
        $wasApproved = $review->exists && $review->status === 'approved';
        $review->fill(['name' => DisplayName::short($customer->name), 'stars' => $stars, 'text' => $text, 'status' => 'pending']);
        if ($review->exists) {
            $review->created_at = now();
        }
        try {
            $review->save();
        } catch (UniqueConstraintViolationException $e) {
            if (! $retry) {
                throw $e;
            }

            return $this->submit($book, $customer, $stars, $text, false); // a parallel request created it first
        }
        if ($wasApproved) {
            $this->recompute($book); // it left the published reviews until approved again
        }

        return $review;
    }

    /**
     * Approve / reject reviews (panel actions), then recompute the rating of every book concerned.
     *
     * @param  iterable<Review>  $reviews
     */
    public function moderate(iterable $reviews, string $status): int
    {
        $changed = 0;
        $books = [];
        foreach ($reviews as $review) {
            if ($review->status === $status) {
                continue;
            }
            $review->update(['status' => $status]);
            $books[$review->book_id] = true;
            $changed++;
        }
        foreach (Book::whereKey(array_keys($books))->get() as $book) {
            $this->recompute($book);
        }

        return $changed;
    }

    /** books.rating = average of the approved app + website reviews (1 decimal), books.reviews_count = their number. */
    public function recompute(Book $book): bool
    {
        $web = $this->websiteReviews($book);
        if (! $web['ok']) {
            return false; // website unreachable: keep the last known numbers rather than dropping its reviews
        }
        $this->store($book, $this->summary($book, $web));

        return true;
    }

    /** @return array{items: list<array>, sum: int, count: int, ok: bool} */
    private function websiteReviews(Book $book): array
    {
        if (! $book->wc_product_id) {
            return ['items' => [], 'sum' => 0, 'count' => 0, 'ok' => true];
        }
        try {
            return $this->website->forProduct((int) $book->wc_product_id, self::LIMIT) + ['ok' => true];
        } catch (Throwable $e) {
            Log::warning('Website product reviews could not be read', ['book' => $book->id, 'product' => $book->wc_product_id, 'error' => $e->getMessage()]);

            return ['items' => [], 'sum' => 0, 'count' => 0, 'ok' => false];
        }
    }

    /** @return array{avg: float, count: int} */
    private function summary(Book $book, array $web): array
    {
        $app = Review::approved()->where('book_id', $book->id)->toBase()
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(stars), 0) as s')->first();
        $count = (int) $app->n + $web['count'];
        $sum = (int) $app->s + $web['sum'];

        return ['avg' => $count ? round($sum / $count, 1) : 0.0, 'count' => $count];
    }

    private function store(Book $book, array $summary): void
    {
        if (abs((float) $book->rating - $summary['avg']) < 0.01 && (int) $book->reviews_count === $summary['count']) {
            return;
        }
        // toBase(): leave updated_at alone, this is derived data
        Book::whereKey($book->id)->toBase()->update(['rating' => $summary['avg'], 'reviews_count' => $summary['count']]);
        $book->forceFill(['rating' => $summary['avg'], 'reviews_count' => $summary['count']])->syncOriginal();
    }
}
