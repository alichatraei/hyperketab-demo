<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    protected $fillable = ['number', 'customer_id', 'wc_order_id', 'status', 'items', 'subtotal', 'discount', 'coupon', 'coupon_off', 'coupon_recorded_at', 'packaging', 'shipping', 'total', 'free_shipping', 'pay_method', 'ship_method', 'address', 'tracking', 'paid_at', 'stock_short'];

    protected $casts = ['items' => 'array', 'address' => 'array', 'free_shipping' => 'boolean', 'paid_at' => 'datetime', 'coupon_recorded_at' => 'datetime', 'stock_short' => 'boolean'];

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
}
