<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShippingMethod extends Model
{
    protected $fillable = ['key', 'title', 'eta', 'cost', 'per_extra', 'cities', 'is_active', 'sort'];

    protected $casts = ['cities' => 'array', 'is_active' => 'boolean', 'cost' => 'integer', 'per_extra' => 'integer'];
}
