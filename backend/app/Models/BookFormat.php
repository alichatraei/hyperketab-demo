<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookFormat extends Model
{
    /** formats the app can sell; a 'summary' (BookFix «خلاصه کتاب») is listed as upcoming only */
    public const SELLABLE = ['ebook', 'audio', 'print'];

    protected $fillable = ['book_id', 'type', 'price', 'old_price', 'meta', 'is_active', 'wc_product_id', 'stock', 'file_path', 'file_key', 'file_iv', 'file_size', 'file_kind', 'sample_path', 'sample_key', 'allow_text_mode', 'duration_sec', 'sample_sec'];

    protected $casts = ['is_active' => 'boolean', 'allow_text_mode' => 'boolean', 'price' => 'integer', 'old_price' => 'integer', 'pages' => 'encrypted:array', 'pages_started_at' => 'datetime'];

    /** never expose the content key or storage paths */
    protected $hidden = ['file_key', 'file_iv', 'file_path', 'sample_key', 'sample_path', 'pages'];

    public function book(): BelongsTo { return $this->belongsTo(Book::class); }
    public function chapters(): HasMany { return $this->hasMany(AudioChapter::class)->orderBy('sort'); }

    /**
     * Can be bought now: print always; an ebook once its file is uploaded, an audiobook once it has chapters.
     * Digital editions priced on the website (BookFix) without their content yet are shown as «به‌زودی».
     */
    public function isReady(): bool
    {
        return match ($this->type) {
            'print' => true,
            'ebook' => $this->file_path !== null,
            'audio' => $this->relationLoaded('chapters') ? $this->chapters->isNotEmpty()
                : (isset($this->attributes['chapters_count']) ? $this->attributes['chapters_count'] > 0 : $this->chapters()->exists()),
            default => false,
        };
    }

    /** SQL twin of isReady() */
    public function scopeReady(Builder $q): Builder
    {
        return $q->where(fn ($w) => $w->where('type', 'print')
            ->orWhere(fn ($e) => $e->where('type', 'ebook')->whereNotNull('file_path'))
            ->orWhere(fn ($a) => $a->where('type', 'audio')->whereHas('chapters')));
    }
}
