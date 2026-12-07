<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\BookFormat;
use App\Models\Customer;
use App\Support\Pdf\PdfException;
use App\Support\Pdf\PdfPageExtractor;
use App\Support\Pdf\PdfParser;
use App\Support\Pdf\PdfStamp;
use App\Support\Phone;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Pages for the web reader. The web app never receives a book's key or whole file: the PDF (and its free sample) is
 * split once into one-page PDFs, still vector (PdfPageExtractor), stored encrypted with a key of their own
 * (AES-256-GCM, iv‖ciphertext‖tag, AAD "<book>/<set>/<page>"), and each page is sent on its own with its reader's
 * account stamped into it (PdfStamp). The native app keeps reading the whole encrypted file offline (ReaderCrypto).
 *
 * book_formats.pages = {full: {dir, count, key}, sample?: {…}} (encrypted cast). The pages are built after an upload
 * (in the upload request for files up to SYNC_MAX_BYTES) and by hk:prepare-pages from cron; until a rebuild is done
 * the previous pages stay in use.
 */
class ReaderPages
{
    /** larger files are left to hk:prepare-pages (cron) rather than the admin's upload request */
    public const SYNC_MAX_BYTES = 25 * 1024 * 1024;

    /** a build still "working" after this long has died (memory / time limit); hk:prepare-pages tries it again */
    public const STALE_MINUTES = 30;

    public const MAX_ATTEMPTS = 3;

    public function __construct(private readonly ReaderCrypto $crypto) {}

    public static function disk(): Filesystem
    {
        return Storage::disk(config('hyperketab.reader.disk'));
    }

    /**
     * Splits the book and its sample into encrypted pages and puts them in place of the previous ones (deleted).
     * On failure the status is 'failed' with the reason, and a RuntimeException with that reason is thrown.
     *
     * @return array{full: int, sample: ?int} page counts
     */
    public function prepare(BookFormat $format): array
    {
        $source = self::source($format);
        $format->forceFill([
            'pages_status' => 'working',
            'pages_error' => null,
            'pages_started_at' => now(),
            'pages_attempts' => min(255, (int) $format->pages_attempts + 1),
        ])->save();
        self::raiseLimits();

        $written = [];
        try {
            if ($format->type !== 'ebook' || ! $format->file_path) {
                throw new RuntimeException('این نسخه فایل کتاب ندارد.');
            }
            if ($format->file_kind !== 'pdf') {
                throw new RuntimeException('نسخه وب فقط از فایل PDF ساخته می‌شود؛ فایل این کتاب EPUB است.');
            }
            $sets = ['full' => $this->split($format, $this->crypto->decrypt($format), 'full', $written)];
            if ($format->sample_key) {
                $sets['sample'] = $this->split($format, $this->crypto->decryptSample($format), 'sample', $written);
            }

            $old = DB::transaction(function () use ($format, $source, $sets) {
                $fresh = BookFormat::whereKey($format->id)->lockForUpdate()->first();
                if (! $fresh || self::source($fresh) !== $source) {
                    return false; // the file was replaced meanwhile: it is 'pending' again and gets its own build
                }
                $old = $fresh->pages ?? [];
                $fresh->forceFill(['pages' => $sets, 'pages_status' => 'ready', 'pages_error' => null, 'pages_attempts' => 0, 'pages_started_at' => null])->save();

                return $old;
            });
            // pages no longer in use: the previous ones, or ours when the file was replaced meanwhile
            self::delete($old === false ? $written : array_diff(array_column($old, 'dir'), array_column($sets, 'dir')));
            $format->refresh();

            return ['full' => $sets['full']['count'], 'sample' => $sets['sample']['count'] ?? null];
        } catch (Throwable $e) {
            self::delete($written);
            $reason = match (true) {
                $e instanceof PdfException => 'فایل PDF خوانده نشد: '.$e->getMessage(),
                $e instanceof RuntimeException => $e->getMessage(),
                default => 'ساخت صفحه‌ها انجام نشد: '.$e->getMessage(),
            };
            $reason = mb_substr($reason, 0, 480);
            BookFormat::whereKey($format->id)->where('pages_status', 'working')
                ->update(['pages_status' => 'failed', 'pages_error' => $reason, 'pages_started_at' => null]);
            $format->refresh();

            throw new RuntimeException($reason, 0, $e);
        }
    }

    /**
     * The pages the web reader may use: the full book or its sample. While a rebuild is pending the previous pages
     * are still served. ApiException (404) when there are none.
     *
     * @return array{dir: string, count: int, key: string}
     */
    public function set(BookFormat $format, bool $sample): array
    {
        $set = ($format->pages ?? [])[$sample ? 'sample' : 'full'] ?? null;
        if (is_array($set) && ($set['count'] ?? 0) > 0) {
            return $set;
        }
        if ($sample && ! $format->sample_key) {
            throw new ApiException('این کتاب نمونه رایگان ندارد.', 404);
        }
        if ($format->file_kind === 'epub' || $format->pages_status === 'failed') {
            throw new ApiException('این کتاب در نسخه وب باز نمی‌شود؛ آن را در اپ اندروید هایپر کتاب بخوانید.', 404, ['code' => 'pages_unavailable']);
        }

        throw new ApiException('نسخه وب این کتاب در حال آماده‌سازی است. چند دقیقه دیگر دوباره امتحان کنید.', 404, ['code' => 'pages_pending']);
    }

    /** Page $n (1-based) as a PDF of its own, not stamped. */
    public function page(BookFormat $format, bool $sample, int $n): string
    {
        $set = $this->set($format, $sample);
        if ($n < 1 || $n > $set['count']) {
            throw new ApiException('این صفحه وجود ندارد.', 404);
        }
        $sealed = self::disk()->get($set['dir'].'/'.$n.'.bin');
        if ($sealed === null || strlen($sealed) < 29) {
            throw new ApiException('این صفحه پیدا نشد. چند دقیقه دیگر دوباره امتحان کنید.', 404);
        }
        $plain = openssl_decrypt(substr($sealed, 12, -16), 'aes-256-gcm', base64_decode($set['key']), OPENSSL_RAW_DATA,
            substr($sealed, 0, 12), substr($sealed, -16), self::aad($format, $sample ? 'sample' : 'full', $n));
        if ($plain === false) {
            throw new RuntimeException("page {$n} of book {$format->book_id} could not be decrypted");
        }

        return $plain;
    }

    /** Page $n stamped for $customer: their account id and phone across the page, and a line along its foot. */
    public function stamped(BookFormat $format, bool $sample, int $n, Customer $customer, ?string $order): string
    {
        [$tile, $footer] = $this->stampLines($customer, $order, $sample);

        return PdfStamp::apply($this->page($format, $sample, $n), $tile, $footer);
    }

    /** @return array{0: string, 1: string} the repeated text and the footer (Latin; PdfStamp drops anything else) */
    public function stampLines(Customer $customer, ?string $order, bool $sample): array
    {
        $id = 'HK-'.$customer->wp_user_id;
        $contact = Phone::normalize($customer->phone) ?? (string) $customer->email;
        $footer = array_filter([
            $sample ? 'Free sample' : 'Personal copy',
            $id,
            $contact,
            $order ? 'Order '.$order : null,
            now()->format('Y-m-d H:i'),
            'hyperketab.com',
        ]);

        return [trim($id.' · '.$contact, ' ·'), implode(' · ', $footer)];
    }

    /** @param  list<string>  $written  directories created so far (removed again on failure) */
    private function split(BookFormat $format, string $pdf, string $set, array &$written): array
    {
        $parser = new PdfParser($pdf);
        if ($parser->isEncrypted()) {
            throw new RuntimeException('این PDF رمز عبور یا قفل دارد؛ نسخه بدون رمز آن را بارگذاری کنید.');
        }
        $pages = new PdfPageExtractor($parser);
        $count = $pages->count();
        if ($count === 0) {
            throw new RuntimeException('صفحه‌ای در این PDF پیدا نشد.');
        }

        $dir = 'pages/'.$format->book_id.'/'.bin2hex(random_bytes(8));
        $written[] = $dir;
        $key = random_bytes(32);
        $disk = self::disk();
        for ($n = 1; $n <= $count; $n++) {
            $page = $pages->page($n - 1);
            if ($n === 1) {
                PdfStamp::apply($page, 'HK-0', 'check'); // the stamp must be able to read what was written
            }
            $iv = random_bytes(12);
            $tag = '';
            $cipher = openssl_encrypt($page, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, self::aad($format, $set, $n), 16);
            if ($cipher === false || ! $disk->put("{$dir}/{$n}.bin", $iv.$cipher.$tag)) {
                throw new RuntimeException('ذخیره صفحه‌ها روی دیسک خصوصی انجام نشد.');
            }
        }

        return ['dir' => $dir, 'count' => $count, 'key' => base64_encode($key)];
    }

    /** What the pages are made from: the stored keys change with every upload. */
    private static function source(BookFormat $format): string
    {
        return hash('sha256', $format->file_key.'|'.$format->sample_key);
    }

    private static function aad(BookFormat $format, string $set, int $n): string
    {
        return $format->book_id.'/'.$set.'/'.$n;
    }

    /** @param  iterable<string>  $dirs */
    private static function delete(iterable $dirs): void
    {
        foreach ($dirs as $dir) {
            if (is_string($dir) && str_starts_with($dir, 'pages/')) {
                rescue(fn () => self::disk()->deleteDirectory($dir), report: false);
            }
        }
    }

    /** Big books need more than a web request's usual limits. */
    private static function raiseLimits(): void
    {
        @set_time_limit(0);
        $limit = (string) ini_get('memory_limit');
        if ($limit !== '-1' && self::bytes($limit) < 1024 ** 3) {
            @ini_set('memory_limit', '1024M');
        }
    }

    private static function bytes(string $v): int
    {
        $n = (int) $v;

        return match (strtolower(substr(trim($v), -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
