<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A book review written in the app (website reviews stay in WooCommerce, see App\Services\WordPress\ProductReviews). */
class Review extends Model
{
    public const STATUSES = ['pending', 'approved', 'rejected'];

    protected $fillable = ['book_id', 'customer_id', 'name', 'stars', 'text', 'status'];

    protected $casts = ['stars' => 'integer'];

    public function book(): BelongsTo { return $this->belongsTo(Book::class); }
    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
    public function scopeApproved($q) { return $q->where('status', 'approved'); }
}
