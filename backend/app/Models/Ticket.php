<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Ticket extends Model
{
    protected $fillable = ['customer_id', 'subject', 'body', 'status', 'answer'];

    public function customer(): BelongsTo { return $this->belongsTo(Customer::class); }
}
