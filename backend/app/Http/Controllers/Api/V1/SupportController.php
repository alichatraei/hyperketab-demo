<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\TicketResource;
use App\Models\Book;
use App\Models\Order;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\Tickets\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «تیکت‌های پشتیبانی» in the app: the customer's own conversations with support (answered in either panel).
 * JSON or multipart/form-data (a message may carry one image or PDF as `attachment`).
 */
class SupportController extends Controller
{
    public function __construct(private readonly TicketService $tickets) {}

    /** GET /support/tickets → {items: [ticket…]}, the latest activity first (no messages) */
    public function index(Request $request): JsonResponse
    {
        $items = Ticket::query()
            ->where('customer_id', $request->user()->id)
            ->with(['latestMessage', 'order:id,number', 'book:id,title'])
            ->withCount(['messages as unread_count' => fn ($q) => $q->where('author', 'staff')->whereNull('read_at')])
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json(['items' => TicketResource::collection($items)->resolve($request)]);
    }

    /** GET /support/summary → {unread, answered, open}: the badge (staff replies not opened yet) and the counts */
    public function summary(Request $request): JsonResponse
    {
        $id = $request->user()->id;
        $counts = Ticket::query()->where('customer_id', $id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return response()->json([
            'unread' => TicketMessage::query()->where('author', 'staff')->whereNull('read_at')
                ->whereHas('ticket', fn ($q) => $q->where('customer_id', $id))->count(),
            'answered' => (int) ($counts['answered'] ?? 0) + (int) ($counts['waiting'] ?? 0),
            'open' => (int) ($counts['open'] ?? 0),
        ]);
    }

    /**
     * POST /support/tickets {subject, body, category?, order?: "HK-…", book_id?, attachment?} → 201 {id, message, ticket}
     * (1.0.3 and older send only {subject, body}).
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'body' => ['required', 'string', 'min:10', 'max:5000'],
            'category' => ['nullable', 'string', Rule::in(array_keys(Ticket::CATEGORIES))],
            'order' => ['nullable', 'string', 'max:20'],
            'book_id' => ['nullable', 'integer'],
            'attachment' => self::fileRules(),
        ], self::messages());
        $customer = $request->user();
        $order = filled($data['order'] ?? null)
            ? Order::query()->where('customer_id', $customer->id)->where('number', $data['order'])->first()
            : null;
        $book = filled($data['book_id'] ?? null) ? Book::query()->find($data['book_id']) : null;

        $ticket = $this->tickets->open($customer, [
            'subject' => $data['subject'], 'body' => $data['body'], 'category' => $data['category'] ?? null,
            'order_id' => $order?->id, 'book_id' => $book?->id,
        ], $this->upload($request));

        return response()->json([
            'id' => (string) $ticket->id,
            'message' => 'تیکت شما ثبت شد. پاسخ را در «تیکت‌های پشتیبانی» می‌بینید و با اعلان خبرتان می‌کنیم.',
            'ticket' => $this->full($ticket, $request),
        ], 201);
    }

    /** GET /support/tickets/{id} → the ticket with its messages; staff replies count as read from now */
    public function show(Request $request, int $ticket): JsonResponse
    {
        $ticket = $this->mine($request, $ticket);
        $this->tickets->markReadByCustomer($ticket);

        return response()->json(['ticket' => $this->full($ticket, $request)]);
    }

    /** POST /support/tickets/{id}/messages {body?, attachment?} → 201 {ticket} (a closed ticket opens again) */
    public function reply(Request $request, int $ticket): JsonResponse
    {
        $ticket = $this->mine($request, $ticket);
        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:5000', 'required_without:attachment'],
            'attachment' => self::fileRules(),
        ], self::messages());
        $this->tickets->customerReply($ticket, $data['body'] ?? null, $this->upload($request));
        $this->tickets->markReadByCustomer($ticket);

        return response()->json(['ticket' => $this->full($ticket->fresh(), $request)], 201);
    }

    /** POST /support/tickets/{id}/close → {ticket} */
    public function close(Request $request, int $ticket): JsonResponse
    {
        $ticket = $this->mine($request, $ticket);
        $this->tickets->close($ticket);

        return response()->json(['ticket' => $this->full($ticket->fresh(), $request)]);
    }

    /**
     * GET /support-files/{message} — an attachment, inline. No bearer token (an <img> cannot send one): the signed,
     * short-lived URL is the permission; only the ticket's owner (this API) and staff (the panels) are given one.
     */
    public function attachment(int $message): StreamedResponse
    {
        $message = TicketMessage::query()->whereNotNull('attachment_path')->findOrFail($message);
        $disk = TicketService::storage();
        abort_unless($disk->exists($message->attachment_path), 404);

        return $disk->response($message->attachment_path, $message->attachment_name, [
            'Content-Type' => $message->attachment_mime,
            'Cache-Control' => 'private, max-age=600',
            'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    private function mine(Request $request, int $id): Ticket
    {
        return Ticket::query()->where('customer_id', $request->user()->id)->findOrFail($id);
    }

    private function full(Ticket $ticket, Request $request): array
    {
        $ticket->load(['messages', 'latestMessage', 'order:id,number', 'book:id,title'])
            ->loadCount(['messages as unread_count' => fn ($q) => $q->where('author', 'staff')->whereNull('read_at')]);

        return (new TicketResource($ticket))->withMessages()->resolve($request);
    }

    private function upload(Request $request): ?UploadedFile
    {
        $file = $request->file('attachment');

        return $file instanceof UploadedFile ? $file : null;
    }

    /** one image or PDF, sniffed from the content (TicketService checks it again before storing) */
    private static function fileRules(): array
    {
        return ['nullable', 'file', 'mimetypes:'.implode(',', array_keys(TicketService::FILE_TYPES)), 'max:'.TicketService::maxKb()];
    }

    private static function messages(): array
    {
        $mb = strtr((string) intdiv(TicketService::maxKb(), 1024), ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);

        return [
            'subject.required' => 'موضوع تیکت را بنویسید.',
            'subject.min' => 'موضوع تیکت کوتاه است.',
            'body.required' => 'متن پیام را بنویسید.',
            'body.min' => 'متن پیام را کامل‌تر بنویسید (دست‌کم ۱۰ حرف).',
            'body.required_without' => 'متن پیام را بنویسید یا فایلی پیوست کنید.',
            'body.max' => 'متن پیام طولانی است.',
            'attachment.mimetypes' => 'فقط تصویر (JPG، PNG، WebP) یا PDF را می‌توانید پیوست کنید.',
            'attachment.max' => "حجم فایل پیوست حداکثر {$mb} مگابایت است.",
            'attachment.file' => 'فایل پیوست دریافت نشد. دوباره انتخابش کنید.',
            'attachment.uploaded' => "فایل پیوست دریافت نشد؛ حجمش حداکثر {$mb} مگابایت باشد.",
        ];
    }
}
