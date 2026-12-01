<?php

// Same as ./artisan, for hosts whose cron only accepts "php <script>.php …" (DirectAdmin restricted cron):
//   cd /home/USER/domains/api.example.com/hkapi; /usr/local/php-8.3/bin/php artisan.php migrate --force >> storage/logs/cron.log 2>&1

use Illuminate\Foundation\Application;
use Symfony\Component\Console\Input\ArgvInput;

define('LARAVEL_START', microtime(true));

require __DIR__.'/vendor/autoload.php';

/** @var Application $app */
$app = require_once __DIR__.'/bootstrap/app.php';

$status = $app->handleCommand(new ArgvInput);

exit($status);
