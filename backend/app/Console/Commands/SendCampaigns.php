<?php

namespace App\Console\Commands;

use App\Services\Campaigns\Runner;
use App\Services\Tickets\ReplyNotifier;
use Illuminate\Console\Command;

/**
 * Sends the «پیام‌های گروهی» that are due, for at most --budget seconds; the next run carries on. Then the support
 * replies' push/SMS still waiting (App\Services\Tickets\ReplyNotifier). Cron, every minute:
 *   cd …/hkapi; /usr/local/php-8.3/bin/php artisan.php hk:send-campaigns >> storage/logs/cron.log 2>&1
 * Prints nothing when there is nothing to send.
 */
class SendCampaigns extends Command
{
    protected $signature = 'hk:send-campaigns {--budget= : seconds to spend (default hyperketab.campaigns.budget)}';

    protected $description = 'Send due push/SMS campaigns and support-reply notifications (resumable, for a once-a-minute cron)';

    public function handle(Runner $runner, ReplyNotifier $tickets): int
    {
        $budget = $this->option('budget');
        foreach ($runner->run($budget !== null ? (float) $budget : null) as $line) {
            $this->line('['.now()->toDateTimeString().'] campaign '.$line);
        }
        // support replies whose push/SMS did not go out right after the reply (or SMS waiting for HK_SMS_HOURS)
        foreach ($tickets->run(microtime(true) + 10) as $line) {
            $this->line('['.now()->toDateTimeString().'] ticket '.$line);
        }

        return self::SUCCESS;
    }
}
