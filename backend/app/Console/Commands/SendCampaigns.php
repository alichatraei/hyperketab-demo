<?php

namespace App\Console\Commands;

use App\Services\Campaigns\Runner;
use Illuminate\Console\Command;

/**
 * Sends the «پیام‌های گروهی» that are due, for at most --budget seconds; the next run carries on. Cron, every minute:
 *   cd …/hkapi; /usr/local/php-8.3/bin/php artisan.php hk:send-campaigns >> storage/logs/cron.log 2>&1
 * Prints nothing when there is nothing to send.
 */
class SendCampaigns extends Command
{
    protected $signature = 'hk:send-campaigns {--budget= : seconds to spend (default hyperketab.campaigns.budget)}';

    protected $description = 'Send due push/SMS campaigns (resumable, for a once-a-minute cron)';

    public function handle(Runner $runner): int
    {
        $budget = $this->option('budget');
        foreach ($runner->run($budget !== null ? (float) $budget : null) as $line) {
            $this->line('['.now()->toDateTimeString().'] campaign '.$line);
        }

        return self::SUCCESS;
    }
}
