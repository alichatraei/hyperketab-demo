<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookFormat extends Model
{
    protected $fillable = ['book_id', 'type', 'price', 'old_price', 'meta', 'is_active', 'wc_product_id', 'stock', 'file_path', 'file_key', 'file_iv', 'file_size', 'file_kind', 'sample_path', 'sample_key', 'allow_text_mode', 'duration_sec', 'sample_sec'];

    protected $casts = ['is_active' => 'boolean', 'allow_text_mode' => 'boolean', 'price' => 'integer', 'old_price' => 'integer'];

    /** never expose the content key or storage paths */
    protected $hidden = ['file_key', 'file_iv', 'file_path', 'sample_key', 'sample_path'];

    public function book(): BelongsTo { return $this->belongsTo(Book::class); }
    public function chapters(): HasMany { return $this->hasMany(AudioChapter::class)->orderBy('sort'); }
}
