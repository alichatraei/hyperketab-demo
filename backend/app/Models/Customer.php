<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;

class Customer extends Authenticatable
{
    use HasApiTokens;

    protected $fillable = ['wp_user_id', 'name', 'phone', 'email', 'last_login_at'];

    protected $hidden = ['wp_pass_fingerprint'];

    protected $casts = ['last_login_at' => 'datetime', 'phone_verified_at' => 'datetime', 'last_active_at' => 'datetime', 'cart_items' => 'array', 'cart_updated_at' => 'datetime'];

    public function devices(): HasMany { return $this->hasMany(Device::class); }
    public function entitlements(): HasMany { return $this->hasMany(Entitlement::class); }
    public function orders(): HasMany { return $this->hasMany(Order::class); }
    public function payments(): HasMany { return $this->hasMany(Payment::class); }
    public function pushTokens(): HasMany { return $this->hasMany(PushToken::class); }
    public function owns(int $bookId, string $format): bool
    {
        return $this->entitlements()->where('book_id', $bookId)->where('format', $format)->exists();
    }
}
