<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * «پیام گروهی»: one message to a segment of app customers, as a push (also kept in the app's bell) and/or an SMS.
 * Composed as a draft, then sent now or at `scheduled_at` by `hk:send-campaigns` (App\Services\Campaigns\Runner).
 */
class Campaign extends Model
{
    public const STATUSES = [
        'draft' => 'پیش‌نویس',
        'scheduled' => 'زمان‌بندی‌شده',
        'sending' => 'در حال ارسال',
        'sent' => 'ارسال شد',
        'cancelled' => 'لغو شد',
        'failed' => 'ناموفق',
    ];

    public const STATUS_COLORS = ['draft' => 'gray', 'scheduled' => 'info', 'sending' => 'warning', 'sent' => 'success', 'cancelled' => 'gray', 'failed' => 'danger'];

    public const LINKS = [
        'none' => 'فقط باز شدن اپ',
        'book' => 'یک کتاب',
        'category' => 'یک دسته‌بندی',
    ];

    protected $fillable = ['title', 'body', 'sms_text', 'link_type', 'book_id', 'category_id', 'send_push', 'send_sms', 'segment', 'segment_params', 'scheduled_at', 'created_by'];

    protected $casts = [
        'send_push' => 'boolean', 'send_sms' => 'boolean', 'segment_params' => 'array',
        'scheduled_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime',
    ];

    protected $attributes = ['status' => 'draft', 'link_type' => 'none', 'send_push' => true, 'send_sms' => false];

    protected static function booted(): void
    {
        static::saving(function (Campaign $c) {
            $c->link_type = isset(self::LINKS[$c->link_type]) ? $c->link_type : 'none';
            if ($c->link_type !== 'book') {
                $c->book_id = null;
            }
            if ($c->link_type !== 'category') {
                $c->category_id = null;
            }
            if (! $c->send_sms) {
                $c->sms_text = null;
            }
        });
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function recipientRows(): HasMany
    {
        return $this->hasMany(CampaignRecipient::class);
    }

    /** waiting for its time, or being sent */
    public function scopeDue(Builder $q): Builder
    {
        return $q->whereIn('status', ['scheduled', 'sending'])
            ->where(fn ($w) => $w->whereNull('scheduled_at')->orWhere('scheduled_at', '<=', now()));
    }

    /** the admin may still change it */
    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'scheduled'], true);
    }

    public function isCancellable(): bool
    {
        return in_array($this->status, ['scheduled', 'sending'], true);
    }

    /**
     * What a tap opens in the app — the push payload and the inbox use the same shape:
     * {link: book, id} → nav.navigate('Book', {id}); {link: category, id, cat} → the Categories tab filtered by name.
     *
     * @return array<string, string>
     */
    public function linkData(): array
    {
        return match (true) {
            $this->link_type === 'book' && $this->book_id !== null => ['link' => 'book', 'id' => (string) $this->book_id],
            $this->link_type === 'category' && $this->category !== null => ['link' => 'category', 'id' => (string) $this->category_id, 'cat' => $this->category->name],
            default => [],
        };
    }

    /** Recounts the totals from the send log (cheap: one grouped query per channel). */
    public function refreshCounts(): void
    {
        $rows = CampaignRecipient::query()->where('campaign_id', $this->id);
        $push = (clone $rows)->whereNotNull('push_status')->selectRaw('push_status, count(*) as n')->groupBy('push_status')->pluck('n', 'push_status');
        $sms = (clone $rows)->whereNotNull('sms_status')->selectRaw('sms_status, count(*) as n')->groupBy('sms_status')->pluck('n', 'sms_status');
        $this->forceFill([
            'recipients' => (clone $rows)->count(),
            'push_sent' => (int) ($push['sent'] ?? 0),
            'push_failed' => (int) ($push['failed'] ?? 0),
            'push_none' => (int) ($push['none'] ?? 0),
            'push_opened' => (clone $rows)->whereNotNull('opened_at')->count(),
            'sms_sent' => (int) ($sms['sent'] ?? 0),
            'sms_failed' => (int) ($sms['failed'] ?? 0),
            'sms_skipped' => (int) ($sms['skipped'] ?? 0),
        ])->save();
    }
}
