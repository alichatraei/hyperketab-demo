<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AudioChapter extends Model
{
    protected $fillable = ['book_format_id', 'sort', 'title', 'duration_sec', 'file_path'];

    protected $hidden = ['file_path'];

    public function format(): BelongsTo { return $this->belongsTo(BookFormat::class, 'book_format_id'); }
}
