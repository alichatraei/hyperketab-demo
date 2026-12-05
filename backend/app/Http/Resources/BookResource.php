<?php

namespace App\Http\Resources;

use App\Models\Book;
use App\Models\BookFormat;
use App\Support\Digits;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * A book in the app's Book shape (src/data/books.ts). Never contains file paths or keys.
 *
 * @mixin Book
 */
class BookResource extends JsonResource
{
    /** single objects are returned bare; lists keep {data: […]} */
    public static $wrap = null;

    /** include audio chapters and similar books (book page) */
    public bool $detail = false;

    public function detailed(): static
    {
        $this->detail = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $active = $this->formats->where('is_active', true)->sortBy(fn ($f) => array_search($f->type, ['ebook', 'audio', 'print', 'summary'], true));
        // `formats` = editions that can be bought now; digital editions priced on the website without their file yet
        // go to `upcoming` («به‌زودی»), which older app versions ignore
        [$formats, $upcoming] = $active->partition(fn ($f) => in_array($f->type, BookFormat::SELLABLE, true) && $f->isReady());
        $formats = $formats->values();
        $audio = $formats->firstWhere('type', 'audio');
        $ebook = $formats->firstWhere('type', 'ebook');
        $audioSec = $audio ? ($audio->duration_sec ?: ($audio->relationLoaded('chapters') ? $audio->chapters->sum('duration_sec') : 0)) : 0;
        $audioMinutes = $audioSec ? (int) round($audioSec / 60) : null;

        $data = [
            'id' => (string) $this->id,
            'title' => $this->title,
            'author' => (string) $this->author,
            'translator' => $this->translator,
            'narrator' => $this->narrator,
            'publisher' => (string) $this->publisher,
            'year' => $this->year,
            'pages' => $this->pages,
            'isbn' => $this->isbn,
            'rating' => (float) $this->rating,
            'reviews' => (int) $this->reviews_count,
            'sales' => (int) $this->sales,
            'addedAt' => $this->created_at?->getTimestampMs(),
            'category' => $this->category?->name ?? '',
            'categoryKey' => $this->category?->icon_key ?? $this->category?->slug,
            'tags' => array_values($this->tags ?? []),
            'description' => (string) $this->description,
            'cover' => self::coverUrl($this->cover_path),
            'formats' => $formats->map(fn ($f) => array_filter([
                'key' => $f->type,
                'price' => (int) $f->price,
                'oldPrice' => $f->old_price && $f->old_price > $f->price ? (int) $f->old_price : null,
                'meta' => (string) $f->meta,
                'inStock' => $f->type === 'print' ? ($f->stock === null || $f->stock > 0) : null,
            ], fn ($v) => $v !== null))->all(),
            'upcoming' => $upcoming->map(fn ($f) => ['key' => $f->type, 'price' => (int) $f->price])->values()->all(),
            'wcId' => $this->wc_product_id ? (string) $this->wc_product_id : null,
            'hasSample' => (bool) ($ebook?->sample_path),
            'audioMinutes' => $audioMinutes,
            'audioDuration' => $audioMinutes ? self::duration($audioMinutes) : null,
        ];

        if ($this->detail) {
            $data['chapters'] = $audio && $audio->relationLoaded('chapters')
                ? $audio->chapters->values()->map(fn ($c, $i) => ['n' => $i + 1, 'title' => $c->title, 'sec' => (int) $c->duration_sec])->all()
                : [];
            if ($this->resource->relationLoaded('similar')) {
                $data['similar'] = BookResource::collection($this->resource->getRelation('similar'))->resolve($request);
            }
        }

        return $data;
    }

    public static function coverUrl(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        return preg_match('#^https?://#', $path) ? $path : Storage::disk('public')->url($path);
    }

    private static function duration(int $min): string
    {
        $h = intdiv($min, 60);
        $m = $min % 60;

        return Digits::persian(implode(' ', array_filter([$h ? "{$h} ساعت" : '', $m ? "{$m} دقیقه" : ''])));
    }
}
