<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\DeviceResource;
use App\Models\Book;
use App\Models\Device;
use App\Services\LicenceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReaderController extends Controller
{
    /** POST /license/{book} — headers X-Device-Id, X-Device-Name, X-Platform; body {sample?} */
    public function licence(Request $request, Book $book, LicenceService $licences): JsonResponse
    {
        $request->validate(['sample' => ['nullable', 'boolean']]);
        abort_unless($book->status === 'published' || $request->user()->owns($book->id, 'ebook'), 404);

        $licence = $licences->issue(
            $request->user(),
            $book,
            $this->header($request, 'X-Device-Id', 100),
            $this->header($request, 'X-Device-Name', 100),
            $this->header($request, 'X-Platform', 20),
            $request->boolean('sample'),
        );

        return response()->json($licence)->header('Cache-Control', 'no-store');
    }

    /** GET /files/{book}?sample=1 — the encrypted envelope (books/<id>.enc.json); the full file only for owners */
    public function file(Request $request, Book $book): StreamedResponse
    {
        $format = $book->formats()->where('type', 'ebook')->first();
        $sample = $request->boolean('sample');
        if (! $format) {
            throw new ApiException('این کتاب نسخه الکترونیک ندارد.', 404);
        }
        if (! $sample && ! $request->user()->owns($book->id, 'ebook')) {
            throw new ApiException('برای دریافت فایل کامل این کتاب ابتدا آن را بخرید.', 403);
        }
        $path = $sample ? $format->sample_path : $format->file_path;
        $disk = Storage::disk(config('hyperketab.reader.disk'));
        if (! $path || ! $disk->exists($path)) {
            throw new ApiException($sample ? 'این کتاب نمونه رایگان ندارد.' : 'فایل این کتاب هنوز آماده نیست.', 404);
        }

        return $disk->response($path, $book->id.($sample ? '.sample' : '').'.enc.json', [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** GET /devices */
    public function devices(Request $request): AnonymousResourceCollection
    {
        return DeviceResource::collection($request->user()->devices()->active()->orderByDesc('last_seen_at')->get());
    }

    /** DELETE /devices/{id} — frees the slot and signs that device out */
    public function removeDevice(Request $request, int $id): JsonResponse
    {
        $customer = $request->user();
        $device = $customer->devices()->active()->findOrFail($id);
        $device->update(['revoked_at' => now()]);
        $customer->tokens()->where('name', 'device:'.$device->device_id)->delete();

        return response()->json(['message' => 'دستگاه حذف شد.']);
    }

    private function header(Request $request, string $name, int $max): ?string
    {
        $v = $request->header($name);

        return $v === null || trim($v) === '' ? null : mb_substr(trim(rawurldecode($v)), 0, $max);
    }
}
