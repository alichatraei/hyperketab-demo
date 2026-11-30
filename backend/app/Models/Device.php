<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Device extends Model
{
    protected $fillable = ['customer_id', 'device_id', 'name', 'platform', 'last_seen_at', 'revoked_at'];

    protected $casts = ['last_seen_at' => 'datetime', 'revoked_at' => 'datetime'];

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function scopeActive($q) { return $q->whereNull('revoked_at'); }
}
