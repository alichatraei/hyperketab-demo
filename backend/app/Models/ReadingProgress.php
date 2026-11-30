<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReadingProgress extends Model
{
    protected $table = 'reading_progress';

    protected $fillable = ['customer_id', 'book_id', 'format', 'page', 'pages', 'position_sec', 'progress'];
}
