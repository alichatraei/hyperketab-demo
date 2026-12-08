<?php

namespace App\Console\Commands;

use App\Services\Push\WebPushCrypto;
use Illuminate\Console\Command;

/**
 * Prints a new VAPID key pair for push to the web app (PWA). Run it on your own computer and paste both lines into
 * the server's .env yourself (`./dphp php artisan hk:vapid-keys`). Generate it once: a new pair silences every
 * phone already subscribed until it opens the app again.
 */
class VapidKeys extends Command
{
    protected $signature = 'hk:vapid-keys';

    protected $description = 'Print a new VAPID key pair (VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY) for Web Push';

    public function handle(): int
    {
        $keys = WebPushCrypto::generateVapidKeys();
        $this->line('VAPID_PUBLIC_KEY='.$keys['public']);
        $this->line('VAPID_PRIVATE_KEY='.$keys['private']);
        $this->newLine();
        $this->comment('Put both lines in the server .env (keep the private key secret; it must not go to git or the app).');

        return self::SUCCESS;
    }
}
