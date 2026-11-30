<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackagingTier extends Model
{
    protected $fillable = ['min_qty', 'max_qty', 'cost', 'per_extra'];

    protected $casts = ['min_qty' => 'integer', 'max_qty' => 'integer', 'cost' => 'integer', 'per_extra' => 'integer'];
}
