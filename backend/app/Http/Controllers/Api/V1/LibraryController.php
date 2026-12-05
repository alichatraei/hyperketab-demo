<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Resources\AnnotationResource;
use App\Http\Resources\LibraryItemResource;
use App\Models\Annotation;
use App\Models\Book;
use App\Models\ReadingProgress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class LibraryController extends Controller
{
    /** GET /library — owned ebooks/audiobooks with reading progress */
    public function index(Request $request): AnonymousResourceCollection
    {
        $customer = $request->user();
        $progress = ReadingProgress::where('customer_id', $customer->id)->get()->keyBy(fn ($p) => $p->book_id.':'.$p->format);
        $items = $customer->entitlements()->with(['book.category', 'book.formats' => fn ($f) => $f->withCount('chapters')])->latest('id')->get()
            ->each(fn ($e) => $e->setRelation('progressRow', $progress->get($e->book_id.':'.$e->format)));

        return LibraryItemResource::collection($items);
    }

    /** POST /progress/{book} {format, page?, pages?, position_sec?, progress} */
    public function progress(Request $request, Book $book): LibraryItemResource
    {
        $data = $request->validate([
            'format' => ['required', 'in:ebook,audio'],
            'page' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'pages' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'position_sec' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'progress' => ['required', 'integer', 'min:0', 'max:100'],
        ]);
        $customer = $request->user();
        $entitlement = $customer->entitlements()->where('book_id', $book->id)->where('format', $data['format'])->first();
        if (! $entitlement) {
            throw new ApiException('این کتاب در کتابخانه شما نیست.', 403);
        }
        $row = ReadingProgress::updateOrCreate(
            ['customer_id' => $customer->id, 'book_id' => $book->id, 'format' => $data['format']],
            collect($data)->except('format')->filter(fn ($v) => $v !== null)->all(),
        );
        $entitlement->setRelation('progressRow', $row);
        $entitlement->setRelation('book', $book->load(['category', 'formats']));

        return new LibraryItemResource($entitlement);
    }

    /** GET /annotations/{book} */
    public function annotations(Request $request, Book $book): AnonymousResourceCollection
    {
        return AnnotationResource::collection(
            Annotation::where('customer_id', $request->user()->id)->where('book_id', $book->id)->orderBy('page')->orderBy('id')->get()
        );
    }

    /** PUT /annotations/{book} {items:[{id, page, rects, quote?, color?, note?}]} — replaces the book's highlights */
    public function syncAnnotations(Request $request, Book $book): AnonymousResourceCollection
    {
        $data = $request->validate([
            'items' => ['present', 'array', 'max:2000'],
            'items.*.id' => ['required', 'string', 'max:40', 'distinct'],
            'items.*.page' => ['required', 'integer', 'min:0', 'max:100000'],
            'items.*.rects' => ['present', 'array', 'max:200'],
            'items.*.quote' => ['nullable', 'string', 'max:5000'],
            'items.*.color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{3,8}$/'],
            'items.*.note' => ['nullable', 'string', 'max:5000'],
        ]);
        $customer = $request->user();
        if (! $customer->owns($book->id, 'ebook')) {
            throw new ApiException('این کتاب در کتابخانه شما نیست.', 403);
        }

        DB::transaction(function () use ($customer, $book, $data) {
            $ids = array_column($data['items'], 'id');
            Annotation::where('customer_id', $customer->id)->where('book_id', $book->id)->whereNotIn('client_id', $ids)->delete();
            foreach ($data['items'] as $it) {
                Annotation::updateOrCreate(
                    ['customer_id' => $customer->id, 'book_id' => $book->id, 'client_id' => $it['id']],
                    ['page' => $it['page'], 'rects' => $it['rects'], 'quote' => $it['quote'] ?? null, 'color' => $it['color'] ?? '#FCE38A', 'note' => $it['note'] ?? null],
                );
            }
        });

        return $this->annotations($request, $book);
    }
}
