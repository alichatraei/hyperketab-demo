<?php

namespace App\Http\Resources;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Category */
class CategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'key' => $this->icon_key ?: $this->slug,
            'slug' => $this->slug,
            'name' => $this->name,
            'count' => (int) ($this->books_count ?? 0),
        ];
    }
}
