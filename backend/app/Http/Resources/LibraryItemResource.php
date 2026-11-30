<?php

namespace App\Http\Resources;

use App\Models\Entitlement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The app's LibItem {bookId, format, progress, page?, pages?, pos?, addedAt, lastAt?} + the book.
 * Resource = an Entitlement with the 'progressRow' relation (ReadingProgress|null) and 'book' set.
 *
 * @mixin Entitlement
 */
class LibraryItemResource extends JsonResource
{
    /** single objects are returned bare; lists keep {data: […]} */
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        $p = $this->resource->relationLoaded('progressRow') ? $this->resource->getRelation('progressRow') : null;

        return [
            'bookId' => (string) $this->book_id,
            'format' => $this->format,
            'progress' => (int) ($p->progress ?? 0),
            'page' => $p?->page,
            'pages' => $p?->pages,
            'pos' => $p?->position_sec,
            'addedAt' => $this->created_at?->getTimestampMs(),
            'lastAt' => $p?->updated_at?->getTimestampMs(),
            'book' => $this->book ? (new BookResource($this->book))->resolve($request) : null,
        ];
    }
}
