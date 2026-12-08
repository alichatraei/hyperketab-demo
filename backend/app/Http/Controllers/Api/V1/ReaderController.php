<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\V1\Concerns\ReadsDeviceHeaders;
use App\Http\Controllers\Controller;
use App\Http\Resources\DeviceResource;
use App\Models\Book;
use App\Models\Device;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\PushToken;
use App\Services\LicenceService;
use App\Services\ReaderPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReaderController extends Controller
{
    use ReadsDeviceHeaders;

    /** POST /license/{book} — headers X-Device-Id, X-Device-Name, X-Platform; body {sample?} */
    public function licence(Request $request, Book $book, LicenceService $licences): JsonResponse
    {
        $request->validate(['sample' => ['nullable', 'boolean']]);
        abort_unless($book->status === 'published' || $request->user()->owns($book->id, 'ebook'), 404);

        [$deviceId, $deviceName, $platform] = $this->deviceHeaders($request);
        $licence = $licences->issue($request->user(), $book, $deviceId, $deviceName, $platform, $request->boolean('sample'), $this->isWeb($request));

        return response()->json($licence)->header('Cache-Control', 'no-store');
    }

    /** GET /files/{book}?sample=1 — the encrypted envelope (books/<id>.enc.json) for the native app; the full file only for owners */
    public function file(Request $request, Book $book): StreamedResponse
    {
        if ($this->isWeb($request)) {
            throw new ApiException('در نسخه وب، کتاب صفحه‌به‌صفحه نمایش داده می‌شود و فایل آن دریافت نمی‌شود.', 403, ['code' => 'web_pages_only']);
        }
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

    /**
     * GET /pages/{book}/{page}?sample=1 — one page of the book (1-based) as a PDF of its own, stamped with the reader's
     * account id, phone and order (web reader). Full pages: owners, on an active device (X-Device-Id); sample pages:
     * anyone signed in.
     */
    public function page(Request $request, Book $book, int $page, ReaderPages $pages, LicenceService $licences): Response
    {
        $customer = $request->user();
        $sample = $request->boolean('sample');
        $entitlement = Entitlement::where('customer_id', $customer->id)->where('book_id', $book->id)->where('format', 'ebook')->first();
        abort_unless($book->status === 'published' || $entitlement, 404);
        $format = $book->formats()->where('type', 'ebook')->first();
        if (! $format || (! $entitlement && ! $format->is_active)) {
            throw new ApiException('این کتاب نسخه الکترونیک ندارد.', 404);
        }
        if (! $sample) {
            if (! $entitlement) {
                throw new ApiException('برای خواندن کامل این کتاب ابتدا آن را بخرید. نمونه رایگان در دسترس است.', 403);
            }
            [$deviceId, $deviceName, $platform] = $this->deviceHeaders($request);
            $known = Device::where('customer_id', $customer->id)->where('device_id', $licences->deviceId($deviceId))->active()->exists();
            if (! $known) {
                $licences->registerDevice($customer, $deviceId, $deviceName, $platform); // device_limit / device_revoked
            }
        }
        $order = $entitlement?->order_id ? Order::whereKey($entitlement->order_id)->value('number') : null;

        return response($pages->stamped($format, $sample, $page, $customer, $order), 200, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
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
        PushToken::forgetDevice($customer->id, $device->device_id);

        return response()->json(['message' => 'دستگاه حذف شد.']);
    }
}
