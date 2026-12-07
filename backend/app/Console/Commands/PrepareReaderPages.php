<?php

namespace App\Console\Commands;

use App\Models\BookFormat;
use App\Services\ReaderPages;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Builds the web reader's pages (ReaderPages) for ebooks that need them: never built (books uploaded before the web
 * reader had pages), replaced since (status pending), or a build that died part-way (status working for more than
 * ReaderPages::STALE_MINUTES; given up after ReaderPages::MAX_ATTEMPTS). Runs every 10 minutes from cron.
 */
class PrepareReaderPages extends Command
{
    protected $signature = 'hk:prepare-pages
        {--book=* : only these book ids (comma-separated too)}
        {--force : build again even when the pages are ready or failed}';

    protected $description = 'Split PDF ebooks into the web reader\'s encrypted one-page PDFs';

    public function handle(ReaderPages $pages): int
    {
        $lock = Cache::lock('hk:prepare-pages', 6 * 3600);
        if (! $lock->get()) {
            $this->info('Another hk:prepare-pages is still running.');

            return self::SUCCESS;
        }

        try {
            $this->recoverStale();

            $ids = array_values(array_filter(array_map('intval', explode(',', implode(',', (array) $this->option('book'))))));
            $query = BookFormat::query()->where('type', 'ebook')->whereNotNull('file_path')->orderBy('id');
            if ($ids) {
                $query->whereIn('book_id', $ids);
            }
            $query->where(fn ($q) => $this->option('force')
                ? $q->whereNull('pages_status')->orWhere('pages_status', '!=', 'working')
                : $q->whereNull('pages_status')->orWhere('pages_status', 'pending'));

            $done = $failed = 0;
            foreach ($query->get() as $format) {
                try {
                    $counts = $pages->prepare($format);
                    $done++;
                    $this->line("book {$format->book_id}: {$counts['full']} pages".($counts['sample'] !== null ? ", sample {$counts['sample']}" : ''));
                } catch (Throwable $e) {
                    $failed++;
                    $this->warn("book {$format->book_id}: ".$e->getMessage());
                }
            }
            if ($done + $failed > 0 || $this->output->isVerbose()) {
                $this->info("Built {$done}, failed {$failed}.");
            }

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    /** Builds that died (PHP memory or time limit): pending again, or failed after MAX_ATTEMPTS. */
    private function recoverStale(): void
    {
        BookFormat::query()
            ->where('pages_status', 'working')
            ->where(fn ($q) => $q->whereNull('pages_started_at')->orWhere('pages_started_at', '<', now()->subMinutes(ReaderPages::STALE_MINUTES)))
            ->get()
            ->each(fn (BookFormat $f) => $f->forceFill($f->pages_attempts >= ReaderPages::MAX_ATTEMPTS
                ? ['pages_status' => 'failed', 'pages_error' => 'ساخت صفحه‌ها چند بار نیمه‌کاره ماند (حافظه یا زمان سرور کافی نبود).', 'pages_started_at' => null]
                : ['pages_status' => 'pending'])->save());
    }
}
