<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BookResource;
use App\Http\Resources\CategoryResource;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use App\Support\Digits;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CatalogController extends Controller
{
    /** GET /categories */
    public function categories(): AnonymousResourceCollection
    {
        return CategoryResource::collection(
            Category::withCount(['books' => fn ($q) => $q->published()])->orderBy('sort')->orderBy('name')->get()
        );
    }

    /** GET /catalog?q=&cat=&fmt=&sort=popular|newest|rating|cheap|expensive&discount=1&page= */
    public function index(Request $request): AnonymousResourceCollection
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'cat' => ['nullable', 'string', 'max:100'],
            'fmt' => ['nullable', 'in:ebook,audio,print'],
            'sort' => ['nullable', 'in:popular,newest,rating,cheap,expensive'],
            'discount' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:60'],
        ]);
        // prices, filters and listing count editions that can be bought now (not «به‌زودی» ones)
        $minPrice = BookFormat::query()->ready()->where('is_active', true)->whereColumn('book_formats.book_id', 'books.id')->selectRaw('MIN(price)');

        $q = Book::published()->with(['category', 'formats' => fn ($f) => $f->withCount('chapters')])
            ->whereHas('formats', fn ($f) => $f->where('is_active', true)->ready())
            ->select('books.*')->selectSub($minPrice, 'min_price');

        if ($term = trim(Digits::latin($data['q'] ?? ''))) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
            $q->where(fn ($w) => $w->where('title', 'like', $like)->orWhere('author', 'like', $like)
                ->orWhere('translator', 'like', $like)->orWhere('narrator', 'like', $like)
                ->orWhere('publisher', 'like', $like)->orWhere('isbn', 'like', $like)->orWhere('tags', 'like', $like));
        }
        if ($cat = $data['cat'] ?? null) {
            $q->whereHas('category', fn ($c) => $c->where('slug', $cat)->orWhere('icon_key', $cat)->orWhere('name', $cat)
                ->when(ctype_digit($cat), fn ($c) => $c->orWhere('id', (int) $cat)));
        }
        if ($fmt = $data['fmt'] ?? null) {
            $q->whereHas('formats', fn ($f) => $f->where('type', $fmt)->where('is_active', true)->ready());
        }
        if ($request->boolean('discount')) {
            $q->whereHas('formats', fn ($f) => $f->where('is_active', true)->ready()->whereNotNull('old_price')->whereColumn('old_price', '>', 'price'));
        }
        match ($data['sort'] ?? 'popular') {
            'newest' => $q->orderByDesc('created_at'),
            'rating' => $q->orderByDesc('rating')->orderByDesc('reviews_count'),
            'cheap' => $q->orderBy('min_price'),
            'expensive' => $q->orderByDesc('min_price'),
            default => $q->orderByDesc('sales'),
        };
        $q->orderByDesc('id');

        return BookResource::collection($q->paginate((int) ($data['per_page'] ?? 20))->withQueryString());
    }

    /** GET /books/{id} — formats (no secrets), audio chapters (no paths), similar books */
    public function show(int $id): BookResource
    {
        $book = Book::published()->with(['category', 'formats.chapters'])->findOrFail($id);
        $similar = Book::published()->with(['category', 'formats' => fn ($f) => $f->withCount('chapters')])
            ->where('id', '!=', $book->id)
            ->when($book->category_id, fn ($q) => $q->where('category_id', $book->category_id))
            ->whereHas('formats', fn ($f) => $f->where('is_active', true)->ready())
            ->orderByDesc('sales')->limit(8)->get();
        $book->setRelation('similar', $similar);

        return (new BookResource($book))->detailed();
    }
}
