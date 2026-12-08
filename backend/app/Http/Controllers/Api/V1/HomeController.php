<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\BookResource;
use App\Models\Book;
use App\Models\HomeItem;
use Illuminate\Http\JsonResponse;

class HomeController extends Controller
{
    /**
     * GET /home — public, cacheable for a minute. What the admin placed on the app's home screen right now
     * («صفحه اصلی اپ»): the top slider and the in-scroll slots, each in the admin's order.
     *   slider: [{id, image, title, link, until}]
     *   slots:  {slot1..slot4: [{id, kind: 'banner', image, ratio, title, link, until} | {id, kind: 'books', title, category: {id, name}, until}]}
     *   link:   {type: 'book', id} | {type: 'category', id, name} | {type: 'url', url} | null
     * until = the end of its schedule (ISO 8601) or null, so a copy kept offline drops it on time.
     * Items whose book is no longer listed or whose category was deleted are left out.
     */
    public function index(): JsonResponse
    {
        $items = HomeItem::live()->with('category:id,name')->orderBy('sort')->orderBy('id')->get();
        // a book link only while the book is listed in the app (published, with an edition on sale)
        $listed = Book::published()
            ->whereIn('id', $items->where('link_type', 'book')->pluck('book_id')->filter()->unique())
            ->whereHas('formats', fn ($f) => $f->where('is_active', true)->ready())
            ->pluck('id')->flip();

        $slider = [];
        $slots = array_fill_keys(HomeItem::SLOTS, []);
        foreach ($items as $item) {
            $out = $this->present($item, $listed->has($item->book_id ?? 0));
            if ($out === null) {
                continue;
            }
            if ($item->placement === 'slider') {
                unset($out['kind'], $out['ratio']);
                $slider[] = $out;
            } elseif (isset($slots[$item->placement])) {
                $slots[$item->placement][] = $out;
            }
        }

        return response()->json(['slider' => $slider, 'slots' => $slots])->header('Cache-Control', 'public, max-age=60');
    }

    private function present(HomeItem $item, bool $bookListed): ?array
    {
        $base = ['id' => (string) $item->id];
        $until = $item->ends_at?->toIso8601String();

        if ($item->kind === 'books') {
            return $item->category
                ? $base + ['kind' => 'books', 'title' => $item->title ?: $item->category->name, 'category' => ['id' => (string) $item->category->id, 'name' => $item->category->name], 'until' => $until]
                : null;
        }

        if (! $item->image_path) {
            return null;
        }
        $link = match ($item->link_type) {
            'book' => $bookListed ? ['type' => 'book', 'id' => (string) $item->book_id] : false,
            'category' => $item->category ? ['type' => 'category', 'id' => (string) $item->category->id, 'name' => $item->category->name] : false,
            'url' => $item->url ? ['type' => 'url', 'url' => $item->url] : false,
            default => null,
        };
        if ($link === false) {
            return null; // what it pointed at is gone
        }
        $ratio = $item->image_w && $item->image_h ? round($item->image_w / $item->image_h, 3) : null;

        return $base + ['kind' => 'banner', 'image' => BookResource::coverUrl($item->image_path), 'ratio' => $ratio, 'title' => $item->title, 'link' => $link, 'until' => $until];
    }
}
