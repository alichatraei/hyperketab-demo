<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ReviewResource;
use App\Models\Book;
use App\Models\Customer;
use App\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function __construct(private readonly ReviewService $reviews) {}

    /**
     * GET /books/{book}/reviews — public; with a customer token the customer's own review is included (first),
     * also while it waits for moderation ({mine: true, status: "pending"}).
     */
    public function index(int $book): JsonResponse
    {
        $book = Book::published()->findOrFail($book);
        $viewer = auth('sanctum')->user();

        return response()->json($this->reviews->listing($book, $viewer instanceof Customer ? $viewer : null));
    }

    /** POST /books/{book}/reviews {stars: 1–5, text: 10–1000 chars} — buyers only; again = rewrite (back to pending) */
    public function store(Request $request, int $book): JsonResponse
    {
        $book = Book::published()->findOrFail($book);
        $customer = $request->user();
        if (! $this->reviews->canReview($customer, $book)) {
            throw new ApiException('نظر دادن برای خریداران این کتاب است.', 403);
        }
        if (is_string($text = $request->input('text'))) {
            $request->merge(['text' => self::clean($text)]);
        }
        $data = $request->validate([
            'stars' => ['required', 'integer', 'between:1,5'],
            'text' => ['required', 'string', 'min:10', 'max:1000', 'not_regex:~(https?://|www\.)~iu'],
        ], [
            'text.not_regex' => 'لطفاً در متن نظر لینک نگذارید.',
        ]);

        $review = $this->reviews->submit($book, $customer, (int) $data['stars'], $data['text']);

        return response()->json([
            'review' => (new ReviewResource($review))->mine()->resolve($request),
            'message' => 'نظر شما ثبت شد و پس از بررسی نمایش داده می‌شود.',
        ], 201);
    }

    /** Plain text: no HTML tags, no control characters, at most one empty line in a row. */
    private static function clean(string $text): string
    {
        $text = strip_tags(str_replace(["\r\n", "\r"], "\n", $text));
        $text = (string) preg_replace('/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}]/u', '', $text); // control chars (ZWNJ stays)
        $text = (string) preg_replace("/[ \t]+\n/u", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/u", "\n\n", $text);

        return trim($text);
    }
}
