<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    protected $fillable = ['customer_id', 'kind', 'order_id', 'amount', 'gateway', 'track_id', 'ref_number', 'card', 'status', 'payload', 'verified_at', 'credited_at', 'wallet_txn', 'return_to'];

    protected $casts = ['payload' => 'array', 'verified_at' => 'datetime', 'credited_at' => 'datetime'];

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function order(): BelongsTo { return $this->belongsTo(Order::class); }
}
