<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A support conversation of an app customer («تیکت‌های پشتیبانی»). The messages are TicketMessage rows; this row
 * keeps what the lists need: status, category, priority, the staff member it is assigned to and the last activity.
 * Writing goes through App\Services\Tickets\TicketService (status changes, files, notifications).
 *
 * status: open (waiting for staff) → answered (staff replied) | waiting (staff asked the customer for something)
 *         → closed (by staff or the customer; a new customer message opens it again)
 */
class Ticket extends Model
{
    /** as the panels show them («open» = the customer is waiting for an answer) */
    public const STATUSES = ['open' => 'در انتظار پاسخ', 'answered' => 'پاسخ داده شد', 'waiting' => 'در انتظار مشتری', 'closed' => 'بسته'];

    public const STATUS_COLORS = ['open' => 'warning', 'answered' => 'success', 'waiting' => 'info', 'closed' => 'gray'];

    public const CATEGORIES = [
        'order' => 'سفارش و ارسال',
        'payment' => 'پرداخت و کیف پول',
        'reading' => 'مطالعه و مشکل فنی',
        'account' => 'حساب کاربری',
        'other' => 'سایر',
    ];

    public const PRIORITIES = ['low' => 'کم', 'normal' => 'عادی', 'high' => 'فوری'];

    public const PRIORITY_COLORS = ['low' => 'gray', 'normal' => 'info', 'high' => 'danger'];

    protected $fillable = ['customer_id', 'subject', 'category', 'priority', 'status', 'order_id', 'book_id', 'assigned_to', 'last_message_at', 'closed_at'];

    protected $attributes = ['category' => 'other', 'priority' => 'normal', 'status' => 'open'];

    protected $casts = ['last_message_at' => 'datetime', 'closed_at' => 'datetime'];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /** @return HasMany<TicketMessage, $this> oldest first */
    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class)->orderBy('id');
    }

    public function latestMessage(): HasOne
    {
        return $this->hasOne(TicketMessage::class)->latestOfMany();
    }

    /** the customer is waiting for staff */
    public function scopeNeedsReply(Builder $query): Builder
    {
        return $query->where('status', 'open');
    }

    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    /** staff replies the customer has not opened yet */
    public function unreadForCustomer(): int
    {
        return $this->messages()->getQuery()->where('author', 'staff')->whereNull('read_at')->count();
    }

    public static function statusLabel(?string $status): string
    {
        return self::STATUSES[$status] ?? (string) $status;
    }

    public static function categoryLabel(?string $category): string
    {
        return self::CATEGORIES[$category] ?? (string) $category;
    }

    public static function priorityLabel(?string $priority): string
    {
        return self::PRIORITIES[$priority] ?? (string) $priority;
    }
}
