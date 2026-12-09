<?php

namespace App\Services\Tickets;

use App\Exceptions\ApiException;
use App\Models\Customer;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

use function Illuminate\Support\defer;

/**
 * Everything that writes a ticket: the customer opens one or writes in it (from the app), staff reply, change the
 * status or assign it (from either panel). Status follows the conversation:
 *   customer writes → open · staff reply → answered (or waiting / closed, as staff choose) · close → closed
 * A staff reply is pushed to the customer's apps and shows in the app's bell; SMS only when staff ask for it.
 * The push goes out right after the panel's response (defer) and, if that never happened, from the
 * once-a-minute cron (hk:send-campaigns → ReplyNotifier::run).
 */
class TicketService
{
    /** what a customer or staff member may attach: mime (sniffed from the content) → stored extension */
    public const FILE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    public function __construct(private readonly ReplyNotifier $notifier) {}

    public static function disk(): string
    {
        return (string) config('hyperketab.tickets.disk', 'local');
    }

    public static function storage(): Filesystem
    {
        return Storage::disk(self::disk());
    }

    public static function maxKb(): int
    {
        return (int) config('hyperketab.tickets.max_kb', 4096);
    }

    /**
     * A new ticket with its first message.
     *
     * @param  array{subject: string, body: string, category?: ?string, order_id?: ?int, book_id?: ?int}  $data
     */
    public function open(Customer $customer, array $data, ?UploadedFile $file = null): Ticket
    {
        $max = (int) config('hyperketab.tickets.max_open', 5);
        if (Ticket::query()->where('customer_id', $customer->id)->where('status', '!=', 'closed')->count() >= $max) {
            throw new ApiException('تیکت‌های باز شما به '.self::fa($max).' رسیده است. لطفاً در همان تیکت‌ها ادامه دهید یا منتظر پاسخ بمانید.', 422, ['code' => 'too_many_open']);
        }

        return DB::transaction(function () use ($customer, $data, $file) {
            $ticket = Ticket::create([
                'customer_id' => $customer->id,
                'subject' => self::clean($data['subject'], 150),
                'category' => array_key_exists($data['category'] ?? '', Ticket::CATEGORIES) ? $data['category'] : 'other',
                'order_id' => $data['order_id'] ?? null,
                'book_id' => $data['book_id'] ?? null,
                'status' => 'open',
                'last_message_at' => now(),
            ]);
            $this->addMessage($ticket, 'customer', $data['body'], $file);

            return $ticket;
        });
    }

    /** The customer writes again (also in a closed ticket: it opens again). */
    public function customerReply(Ticket $ticket, ?string $body, ?UploadedFile $file = null): TicketMessage
    {
        return DB::transaction(function () use ($ticket, $body, $file) {
            $message = $this->addMessage($ticket, 'customer', $body, $file);
            $ticket->forceFill(['status' => 'open', 'closed_at' => null, 'last_message_at' => now()])->save();

            return $message;
        });
    }

    /**
     * A staff reply. $status: what the ticket becomes (answered, waiting for the customer, or closed with this reply).
     * $sms: also tell the customer by SMS (campaign line, inside HK_SMS_HOURS; see ReplyNotifier).
     */
    public function staffReply(Ticket $ticket, User $user, ?string $body, ?UploadedFile $file = null, string $status = 'answered', bool $sms = false): TicketMessage
    {
        $status = in_array($status, ['answered', 'waiting', 'closed'], true) ? $status : 'answered';
        $message = DB::transaction(function () use ($ticket, $user, $body, $file, $status, $sms) {
            $message = $this->addMessage($ticket, 'staff', $body, $file, $user, [
                'notify_status' => 'pending',
                'sms_status' => $sms && Phone::normalize($ticket->customer?->phone) ? 'pending' : null,
            ]);
            $ticket->forceFill([
                'status' => $status,
                'closed_at' => $status === 'closed' ? now() : null,
                'last_message_at' => now(),
                // the first person to answer an unassigned ticket takes it
                'assigned_to' => $ticket->assigned_to ?? $user->id,
            ])->save();
            // everything the customer wrote before this reply has been read
            $ticket->messages()->getQuery()->where('author', 'customer')->whereNull('read_at')->update(['read_at' => now()]);

            return $message;
        });

        $id = $ticket->id;
        defer(fn () => $this->notifier->notify($id), 'ticket-notify-'.$id);

        return $message;
    }

    public function setStatus(Ticket $ticket, string $status): void
    {
        if (! array_key_exists($status, Ticket::STATUSES)) {
            throw new RuntimeException("unknown ticket status {$status}");
        }
        $ticket->forceFill(['status' => $status, 'closed_at' => $status === 'closed' ? ($ticket->closed_at ?? now()) : null])->save();
    }

    public function close(Ticket $ticket): void
    {
        $this->setStatus($ticket, 'closed');
    }

    /** staff opened the ticket: the customer's messages count as seen */
    public function markSeenByStaff(Ticket $ticket): void
    {
        $ticket->messages()->getQuery()->where('author', 'customer')->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** the customer opened the ticket: staff replies are read (the badge and the bell row clear) */
    public function markReadByCustomer(Ticket $ticket): void
    {
        $ticket->messages()->getQuery()->where('author', 'staff')->whereNull('read_at')->update(['read_at' => now()]);
    }

    /** @param  array<string, mixed>  $extra */
    private function addMessage(Ticket $ticket, string $author, ?string $body, ?UploadedFile $file, ?User $user = null, array $extra = []): TicketMessage
    {
        $body = $body === null ? '' : self::clean($body, 5000, multiline: true);
        if ($body === '' && ! $file) {
            throw new ApiException('متن پیام را بنویسید یا فایلی پیوست کنید.');
        }
        $attachment = $file ? $this->store($ticket, $file) : [];

        return $ticket->messages()->create($extra + $attachment + [
            'author' => $author,
            'user_id' => $user?->id,
            'body' => $body === '' ? null : $body,
        ]);
    }

    /**
     * Copies an upload to tickets/{ticket}/{ulid}.{ext} on the private disk. The type comes from the content, not the
     * name: only images (jpg, png, webp) and PDF.
     *
     * @return array{attachment_path: string, attachment_name: string, attachment_mime: string, attachment_size: int}
     */
    public function store(Ticket $ticket, UploadedFile $file): array
    {
        $tooBig = 'حجم فایل پیوست حداکثر '.self::fa(intdiv(self::maxKb(), 1024)).' مگابایت است.';
        if ((int) $file->getSize() > self::maxKb() * 1024) {
            throw new ApiException($tooBig);
        }
        $contents = (string) $file->get();
        $size = strlen($contents);
        if ($size === 0) {
            throw new ApiException('فایل پیوست خالی است. دوباره انتخابش کنید.');
        }
        if ($size > self::maxKb() * 1024) {
            throw new ApiException($tooBig);
        }
        $mime = self::sniff($contents);
        $ext = $mime ? self::FILE_TYPES[$mime] : null;
        if ($ext === null) {
            throw new ApiException('فقط تصویر (JPG، PNG، WebP) یا PDF را می‌توانید پیوست کنید.');
        }
        $path = 'tickets/'.$ticket->id.'/'.Str::lower((string) Str::ulid()).'.'.$ext;
        if (! self::storage()->put($path, $contents)) {
            throw new RuntimeException('ذخیره فایل پیوست روی دیسک خصوصی انجام نشد.');
        }

        return [
            'attachment_path' => $path,
            'attachment_name' => self::fileName($file->getClientOriginalName(), $ext),
            'attachment_mime' => $mime,
            'attachment_size' => $size,
        ];
    }

    /** the type from the file's first bytes (never from its name): JPEG, PNG, WebP or PDF, else null */
    public static function sniff(string $contents): ?string
    {
        return match (true) {
            str_starts_with($contents, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($contents, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($contents, 'RIFF') && substr($contents, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($contents, '%PDF-') => 'application/pdf',
            default => null,
        };
    }

    /** a safe display name with the extension that matches the content */
    public static function fileName(?string $original, string $ext): string
    {
        $base = pathinfo((string) $original, PATHINFO_FILENAME);
        $base = trim(preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', $base) ?? '');
        $base = mb_substr($base !== '' ? $base : 'پیوست', 0, 100);

        return $base.'.'.$ext;
    }

    /**
     * Trims, drops control characters and caps the length; messages keep their line breaks, a subject becomes one
     * line. The Persian zero-width non-joiner (نیم‌فاصله) and direction marks stay. Shown escaped everywhere.
     */
    public static function clean(string $text, int $max, bool $multiline = false): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = (string) preg_replace('/[\x{00}-\x{08}\x{0B}\x{0C}\x{0E}-\x{1F}\x{7F}]/u', '', $text);
        if ($multiline) {
            $text = (string) preg_replace("/[ \t]+\n/u", "\n", $text);
            $text = (string) preg_replace("/\n{3,}/u", "\n\n", $text);
        } else {
            $text = (string) preg_replace('/\s+/u', ' ', $text);
        }

        return mb_substr(trim($text), 0, $max);
    }

    private static function fa(int $n): string
    {
        return strtr((string) $n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }
}
