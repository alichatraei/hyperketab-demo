<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingOffer extends Model
{
    protected $fillable = ['type', 'threshold', 'is_active', 'starts_at', 'ends_at', 'note'];

    protected $casts = ['is_active' => 'boolean', 'threshold' => 'integer', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];

    /** active and inside its date window right now */
    public function scopeLive($q)
    {
        $now = now();
        return $q->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>=', $now));
    }
}
