<?php

namespace App\Services\Tickets;

use App\Models\PushToken;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Services\Push\PushSender;
use App\Services\Sms\BulkSms;
use App\Support\Phone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells the customer that staff replied to their ticket:
 * - push to every app of theirs (FCM / Web Push, the same sender as «پیام‌های گروهی»); tapping it opens the ticket.
 *   With no app to push to, the reply still shows in the app's bell (GET /me/notifications) and on the ticket.
 * - SMS, only when the staff member asked for it: one short text on the campaign line (BulkSms), inside HK_SMS_HOURS;
 *   outside them it waits for the next cron run in hours. A failed SMS is not retried (it may have been charged).
 * Several replies waiting for the same ticket make one push / one SMS.
 */
class ReplyNotifier
{
    public function __construct(private readonly PushSender $push, private readonly BulkSms $sms) {}

    /** Everything still waiting, for at most until $deadline (microtime). @return list<string> for the cron log */
    public function run(?float $deadline = null): array
    {
        $deadline ??= microtime(true) + 20;
        $smsNow = BulkSms::withinHours();
        $ids = TicketMessage::query()
            ->where('author', 'staff')
            // an SMS waiting for HK_SMS_HOURS is left alone until then (no cron log line every minute all night)
            ->where(fn ($q) => $q->where('notify_status', 'pending')->when($smsNow, fn ($q) => $q->orWhere('sms_status', 'pending')))
            ->distinct()->orderBy('ticket_id')->limit(100)->pluck('ticket_id');
        $log = [];
        foreach ($ids as $id) {
            if (microtime(true) >= $deadline) {
                break;
            }
            if ($line = $this->notify((int) $id)) {
                $log[] = $line;
            }
        }

        return $log;
    }

    /** One ticket's waiting notifications (null: nothing to do, or another run is busy with it). */
    public function notify(int $ticketId): ?string
    {
        $lock = Cache::lock('hk:ticket-notify:'.$ticketId, 120);
        if (! $lock->get()) {
            return null;
        }
        try {
            $ticket = Ticket::query()->with('customer')->find($ticketId);
            if (! $ticket) {
                return null;
            }
            $pending = $ticket->messages()->getQuery()->where('author', 'staff')
                ->where(fn ($q) => $q->where('notify_status', 'pending')->orWhere('sms_status', 'pending'))
                ->get();
            if ($pending->isEmpty()) {
                return null;
            }
            $parts = [];
            $push = $pending->where('notify_status', 'pending');
            if ($push->isNotEmpty()) {
                $parts[] = 'push '.$this->pushTo($ticket, $push->last(), $push->modelKeys());
            }
            $sms = $pending->where('sms_status', 'pending');
            if ($sms->isNotEmpty()) {
                $parts[] = 'sms '.$this->smsTo($ticket, $sms->modelKeys());
            }

            return "#{$ticket->id} ".implode(' · ', $parts);
        } catch (Throwable $e) {
            Log::warning('ticket notification failed', ['ticket' => $ticketId, 'error' => $e->getMessage()]);

            return "#{$ticketId} error: ".mb_substr($e->getMessage(), 0, 120);
        } finally {
            $lock->release();
        }
    }

    /** @param  list<int>  $ids */
    private function pushTo(Ticket $ticket, TicketMessage $latest, array $ids): string
    {
        $tokens = $ticket->customer_id ? PushToken::query()->where('customer_id', $ticket->customer_id)->get() : collect();
        if ($tokens->isEmpty()) {
            $status = 'none';
        } else {
            $results = $this->push->send($tokens, self::title(), self::body($ticket, $latest), self::data($ticket, $latest));
            $statuses = array_column($results, 'status');
            $status = in_array('sent', $statuses, true) ? 'sent' : (array_unique($statuses) === ['dead'] ? 'none' : 'failed');
        }
        TicketMessage::query()->whereKey($ids)->update(['notify_status' => $status, 'updated_at' => now()]);

        return $status;
    }

    /** @param  list<int>  $ids */
    private function smsTo(Ticket $ticket, array $ids): string
    {
        $phone = Phone::normalize($ticket->customer?->phone);
        if (! $phone) {
            $status = 'failed';
        } elseif (! BulkSms::withinHours()) {
            return 'waiting for SMS hours';
        } else {
            $res = $this->sms->send([$phone], self::smsText($ticket));
            $status = $res['ok'] ? 'sent' : 'failed';
            if (! $res['ok']) {
                Log::warning('ticket SMS failed', ['ticket' => $ticket->id, 'error' => $res['error']]);
            }
        }
        TicketMessage::query()->whereKey($ids)->update(['sms_status' => $status, 'updated_at' => now()]);

        return $status;
    }

    public static function title(): string
    {
        return 'پاسخ پشتیبانی هایپر کتاب';
    }

    public static function body(Ticket $ticket, TicketMessage $message): string
    {
        return '«'.mb_strimwidth($ticket->subject, 0, 60, '…').'»: '.$message->excerpt(110);
    }

    /** what a tap opens (the same keys the app's bell rows carry): the ticket, and which reply it was */
    public static function data(Ticket $ticket, TicketMessage $message): array
    {
        return ['link' => 'ticket', 'id' => (string) $ticket->id, 'mid' => (string) $message->id];
    }

    /** one SMS part (70 Persian characters) where possible */
    public static function smsText(Ticket $ticket): string
    {
        return 'هایپر کتاب: به تیکت شما پاسخ دادیم. اپ › پروفایل › تیکت‌های پشتیبانی';
    }
}
