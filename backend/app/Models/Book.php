<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Book extends Model
{
    protected $fillable = ['title', 'slug', 'author', 'translator', 'narrator', 'publisher', 'year', 'isbn', 'pages', 'category_id', 'tags', 'description', 'cover_path', 'rating', 'reviews_count', 'sales', 'status', 'wc_product_id', 'wc_hidden_at', 'created_by'];

    protected $casts = ['tags' => 'array', 'rating' => 'float', 'year' => 'integer', 'pages' => 'integer', 'wc_hidden_at' => 'datetime'];

    public function category(): BelongsTo { return $this->belongsTo(Category::class); }
    public function formats(): HasMany { return $this->hasMany(BookFormat::class); }
    public function reviews(): HasMany { return $this->hasMany(Review::class); }
    public function format(string $type): ?BookFormat { return $this->formats->firstWhere('type', $type); }
    public function scopePublished($q) { return $q->where('status', 'published'); }
}
