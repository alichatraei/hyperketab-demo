<?php

namespace App\Models;

use App\Services\Tickets\TicketService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;

/**
 * One message of a ticket, from the customer or from staff, with an optional image or PDF on the private disk.
 * The file is only reachable through a short-lived signed URL (GET /api/v1/support-files/{id}) that the API hands to
 * the ticket's owner and the panels render for staff.
 */
class TicketMessage extends Model
{
    protected $fillable = [
        'ticket_id', 'author', 'user_id', 'body',
        'attachment_path', 'attachment_name', 'attachment_mime', 'attachment_size',
        'read_at', 'notify_status', 'sms_status',
    ];

    protected $casts = ['read_at' => 'datetime', 'attachment_size' => 'integer'];

    protected $hidden = ['attachment_path'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** the staff member who wrote it */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isStaff(): bool
    {
        return $this->author === 'staff';
    }

    public function hasAttachment(): bool
    {
        return filled($this->attachment_path);
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->attachment_mime, 'image/');
    }

    /** absolute, signed, valid $minutes (default hyperketab.tickets.link_minutes) */
    public function attachmentUrl(?int $minutes = null): ?string
    {
        if (! $this->hasAttachment()) {
            return null;
        }
        $minutes ??= (int) config('hyperketab.tickets.link_minutes', 60);

        return url(URL::temporarySignedRoute('api.support.file', now()->addMinutes($minutes), ['message' => $this->id], absolute: false));
    }

    /** short text for lists and notifications («فایل پیوست» when only a file was sent) */
    public function excerpt(int $length = 90): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', (string) $this->body) ?? '');
        if ($text === '') {
            return $this->hasAttachment() ? ($this->isImage() ? 'تصویر پیوست' : 'فایل پیوست') : '';
        }

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1).'…' : $text;
    }

    public function disk(): string
    {
        return TicketService::disk();
    }
}
