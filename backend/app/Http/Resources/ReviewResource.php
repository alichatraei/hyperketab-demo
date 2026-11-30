<?php

namespace App\Http\Resources;

use App\Models\Review;
use App\Support\DisplayName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An app review in the app's review shape: {id: "a-15", name, stars, text, at (ms), mine}. The viewer's own review
 * also carries its moderation status ("pending" until approved). Website reviews have the same shape with "w-" ids
 * (App\Services\WordPress\ProductReviews).
 *
 * @mixin Review
 */
class ReviewResource extends JsonResource
{
    public static $wrap = null;

    public bool $mine = false;

    public function mine(bool $mine = true): static
    {
        $this->mine = $mine;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => 'a-'.$this->id,
            'name' => DisplayName::short($this->name),
            'stars' => (int) $this->stars,
            'text' => (string) $this->text,
            'at' => $this->created_at?->getTimestampMs() ?? 0,
            'mine' => $this->mine,
        ] + ($this->mine ? ['status' => $this->status] : []);
    }
}
