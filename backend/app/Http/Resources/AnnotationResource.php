<?php

namespace App\Http\Resources;

use App\Models\Annotation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Annotation */
class AnnotationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->client_id,
            'page' => (int) $this->page,
            'rects' => $this->rects ?? [],
            'quote' => $this->quote,
            'color' => $this->color,
            'note' => $this->note,
            'at' => $this->updated_at?->getTimestampMs(),
        ];
    }
}
