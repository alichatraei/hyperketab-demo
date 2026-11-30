<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ReadsDeviceHeaders;
use App\Http\Controllers\Controller;
use App\Models\AudioChapter;
use App\Models\Book;
use App\Models\BookFormat;
use App\Services\AudioService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AudioController extends Controller
{
    use ReadsDeviceHeaders;

    /**
     * GET /audio/{book} — headers X-Device-Id, X-Device-Name, X-Platform →
     * {owned, sampleSec, expiresAt, chapters: [{n, title, sec, url}]} (signed URLs, valid 6 hours)
     */
    public function show(Request $request, Book $book, AudioService $audio): JsonResponse
    {
        abort_unless($book->status === 'published' || $request->user()->owns($book->id, 'audio'), 404);
        [$deviceId, $deviceName, $platform] = $this->deviceHeaders($request);

        return response()->json($audio->playlist($request->user(), $book, $deviceId, $deviceName, $platform))
            ->header('Cache-Control', 'no-store');
    }

    /** GET /audio-files/{chapter}?expires=…&signature=… — a chapter (URL from show, owners only) */
    public function chapter(Request $request, AudioChapter $chapter, AudioService $audio): Response
    {
        return $audio->stream($request, $chapter->file_path);
    }

    /** GET /audio-sample/{format}?expires=…&signature=… — the free sample of an audio edition */
    public function sample(Request $request, BookFormat $format, AudioService $audio): Response
    {
        abort_unless($format->type === 'audio', 404);

        return $audio->stream($request, $format->sample_path);
    }
}
