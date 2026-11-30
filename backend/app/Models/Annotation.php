<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Annotation extends Model
{
    protected $fillable = ['customer_id', 'book_id', 'client_id', 'page', 'rects', 'quote', 'color', 'note'];

    protected $casts = ['rects' => 'array'];
}
