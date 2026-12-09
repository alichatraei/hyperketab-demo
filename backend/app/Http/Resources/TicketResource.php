<?php

namespace App\Http\Resources;

use App\Models\Ticket;
use App\Models\TicketMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A ticket for the app (src/api/index.ts › Ticket): ids as strings, times in ms.
 * {id, subject, category, status, priority, at, lastAt, unread, last: {from, text, at}|null, order: "HK-…"|null,
 *  book: {id, title}|null, messages?: [{id, from, body, at, seen, attachment: {name, mime, size, image, url}|null}]}
 * Staff replies carry no staff name (from: "staff" → «پشتیبانی هایپر کتاب» in the app).
 *
 * @mixin Ticket
 */
class TicketResource extends JsonResource
{
    private bool $withMessages = false;

    public function withMessages(): static
    {
        $this->withMessages = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        $last = $this->relationLoaded('latestMessage') ? $this->latestMessage : null;
        $data = [
            'id' => (string) $this->id,
            'subject' => $this->subject,
            'category' => $this->category,
            'status' => $this->status,
            'priority' => $this->priority,
            'at' => $this->created_at?->getTimestampMs(),
            'lastAt' => ($this->last_message_at ?? $this->created_at)?->getTimestampMs(),
            'unread' => (int) ($this->unread_count ?? 0),
            'last' => $last ? ['from' => $last->author, 'text' => $last->excerpt(), 'at' => $last->created_at?->getTimestampMs()] : null,
            'order' => $this->relationLoaded('order') ? $this->order?->number : null,
            'book' => $this->relationLoaded('book') && $this->book ? ['id' => (string) $this->book->id, 'title' => $this->book->title] : null,
        ];
        if ($this->withMessages) {
            $data['messages'] = $this->messages->map(fn (TicketMessage $m) => self::message($m))->values()->all();
        }

        return $data;
    }

    public static function message(TicketMessage $m): array
    {
        return [
            'id' => (string) $m->id,
            'from' => $m->author,
            'body' => (string) $m->body,
            'at' => $m->created_at?->getTimestampMs(),
            // customer messages: staff have opened the ticket since
            'seen' => $m->read_at !== null,
            'attachment' => $m->hasAttachment() ? [
                'name' => $m->attachment_name,
                'mime' => $m->attachment_mime,
                'size' => $m->attachment_size,
                'image' => $m->isImage(),
                'url' => $m->attachmentUrl(),
            ] : null,
        ];
    }
}
