<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\AudioChapter;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Customer;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Audiobooks. GET /audio/{book} hands out short-lived signed URLs (routes audio.chapter / audio.sample, no
 * bearer token: audio players cannot always send headers): every chapter for owners — after the same device
 * check as the ebook licence — and only the separate free-sample file for everyone else. Files live on the
 * private disk (hyperketab.reader.disk) and are streamed with HTTP Range support.
 */
class AudioService
{
    public const URL_TTL_HOURS = 6;

    /** Content-Type by file extension (chapter uploads are named by their detected type: mp3, m4a, adts, ogx…) */
    public const MIME = [
        'mp3' => 'audio/mpeg', 'mpga' => 'audio/mpeg',
        'm4a' => 'audio/mp4', 'm4b' => 'audio/mp4', 'mp4a' => 'audio/mp4', 'f4a' => 'audio/mp4', 'mp4' => 'audio/mp4',
        'aac' => 'audio/aac', 'adts' => 'audio/aac',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'ogx' => 'audio/ogg', 'opus' => 'audio/ogg',
        'wav' => 'audio/wav', 'flac' => 'audio/flac',
    ];

    public function __construct(private readonly LicenceService $licences) {}

    public static function disk(): FilesystemAdapter
    {
        return Storage::disk(config('hyperketab.reader.disk'));
    }

    public static function mimeType(string $path): ?string
    {
        return self::MIME[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null;
    }

    /**
     * The player's playlist: {owned, sampleSec, expiresAt (ms), chapters: [{n, title, sec, url}]}.
     *
     * @return array{owned: bool, sampleSec: ?int, expiresAt: int, chapters: list<array{n: int, title: string, sec: int, url: string}>}
     */
    public function playlist(Customer $customer, Book $book, ?string $deviceId, ?string $deviceName = null, ?string $platform = null): array
    {
        $owned = $customer->owns($book->id, 'audio');
        $format = $book->formats()->where('type', 'audio')->first();
        if (! $format || (! $owned && ! $format->is_active)) {
            throw new ApiException('این کتاب نسخه صوتی ندارد.', 404);
        }
        $this->licences->deviceId($deviceId); // 422 without X-Device-Id, as for the ebook licence
        $expires = Carbon::createFromTimestamp(now()->addHours(self::URL_TTL_HOURS)->getTimestamp());

        if (! $owned) {
            return $this->samplePlaylist($format, $expires);
        }

        $chapters = $format->chapters()->orderBy('id')->whereNotNull('file_path')->where('file_path', '!=', '')->get();
        if ($chapters->isEmpty()) {
            throw new ApiException('فایل‌های صوتی این کتاب هنوز آماده نیست.', 404);
        }
        // full content → same device rules as the ebook licence (limit, revoked devices)
        $this->licences->registerDevice($customer, $deviceId, $deviceName, $platform);

        return [
            'owned' => true,
            'sampleSec' => null,
            'expiresAt' => $expires->getTimestamp() * 1000,
            'chapters' => $chapters->values()->map(fn (AudioChapter $c, int $i) => [
                'n' => $i + 1,
                'title' => $c->title,
                'sec' => (int) $c->duration_sec,
                'url' => $this->signedUrl('audio.chapter', ['chapter' => $c->id], $expires),
                // for offline copies on the phone (iOS players need a real audio extension)
                'ext' => self::ext($c->file_path),
            ])->all(),
        ];
    }

    /** Non-owners: only the free-sample file (never a chapter URL). */
    private function samplePlaylist(BookFormat $format, Carbon $expires): array
    {
        if (! $format->sample_path || ! self::disk()->exists($format->sample_path)) {
            throw new ApiException('این کتاب نمونه صوتی ندارد.', 404);
        }
        $sec = (int) $format->sample_sec;

        return [
            'owned' => false,
            'sampleSec' => $sec,
            'expiresAt' => $expires->getTimestamp() * 1000,
            'chapters' => [[
                'n' => 1,
                'title' => 'نمونه رایگان',
                'sec' => $sec,
                'url' => $this->signedUrl('audio.sample', ['format' => $format->id], $expires),
                'ext' => self::ext($format->sample_path),
            ]],
        ];
    }

    private static function ext(?string $path): string
    {
        $ext = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));

        return in_array($ext, ['mp3', 'm4a', 'mp4', 'aac', 'ogg', 'wav'], true) ? $ext : 'mp3';
    }

    /** Absolute URL, signed over the path only (`signed:relative`) so http↔https or proxy host changes cannot break it. */
    private function signedUrl(string $route, array $params, Carbon $expires): string
    {
        return url(URL::temporarySignedRoute($route, $expires, $params, absolute: false));
    }

    /**
     * A file of the private disk as audio. Local disks: BinaryFileResponse (Range → 206 Partial Content);
     * cloud disks: a redirect to the disk's own temporary URL, or a plain stream as a last resort.
     */
    public function stream(Request $request, ?string $path): Response
    {
        $disk = self::disk();
        if (! $path || ! $disk->exists($path)) {
            throw new ApiException('فایل صوتی پیدا نشد.', 404);
        }
        $type = self::mimeType($path) ?? (rescue(fn () => $disk->mimeType($path), null, false) ?: 'application/octet-stream');
        $cache = 'private, max-age='.(self::URL_TTL_HOURS * 3600);

        if ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $response = response()->file($disk->path($path), ['Content-Type' => $type, 'Accept-Ranges' => 'bytes']);
            $response->headers->set('Cache-Control', $cache); // BinaryFileResponse is "public" by default

            return $response;
        }

        if ($disk->providesTemporaryUrls()) {
            $until = $request->integer('expires') > time() ? Carbon::createFromTimestamp($request->integer('expires')) : now()->addHour();
            $options = $disk instanceof AwsS3V3Adapter ? ['ResponseContentType' => $type, 'ResponseCacheControl' => $cache] : [];

            return redirect()->away($disk->temporaryUrl($path, $until, $options));
        }

        return $disk->response($path, basename($path), ['Content-Type' => $type, 'Cache-Control' => $cache, 'Accept-Ranges' => 'none'], 'inline');
    }
}
