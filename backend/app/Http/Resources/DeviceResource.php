<?php

namespace App\Http\Resources;

use App\Models\Device;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Device */
class DeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'name' => $this->name ?: ($this->platform ?: 'دستگاه'),
            'platform' => $this->platform,
            'at' => ($this->last_seen_at ?? $this->created_at)?->getTimestampMs(),
            'current' => $request->header('X-Device-Id') !== null && $request->header('X-Device-Id') === $this->device_id,
        ];
    }
}
