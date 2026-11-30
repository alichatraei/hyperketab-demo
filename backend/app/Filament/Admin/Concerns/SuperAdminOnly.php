<?php

namespace App\Filament\Admin\Concerns;

use App\Models\User;

/**
 * Defence in depth for the «مدیریت کل» resources/pages: the admin panel already only admits role=super
 * (User::canAccessPanel), this also blocks them if a resource is ever registered elsewhere.
 */
trait SuperAdminOnly
{
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isSuper() && parent::canAccess();
    }
}
