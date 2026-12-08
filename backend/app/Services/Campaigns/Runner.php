<?php

namespace App\Services\Campaigns;

use App\Filament\Support\Fa;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Customer;
use App\Models\PushToken;
use App\Services\Push\PushSender;
use App\Services\Sms\BulkSms;
use App\Support\Phone;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Sends due campaigns, a little at a time: `hk:send-campaigns` runs it every minute from cron (the host has no queue
 * worker) and each run stops after its time budget; the next run carries on where it stopped.
 *
 * 1. A campaign whose time has come gets its audience written to campaign_recipients (one row per customer).
 * 2. Push: 200 customers at a time, every app of theirs. A customer without one still sees it in the app's bell.
 * 3. SMS: 200 numbers per panel call, only inside HK_SMS_HOURS. A failed call is never retried (it may have been
 *    charged): the rest of that campaign's SMS stop and the panel shows why.
 */
class Runner
{
    public function __construct(
        private readonly Audience $audience,
        private readonly PushSender $push,
        private readonly BulkSms $sms,
    ) {}

    /** @return list<string> what happened (for the cron log); empty when there was nothing to do */
    public function run(?float $budget = null): array
    {
        $lock = Cache::lock('hk:send-campaigns', 600);
        if (! $lock->get()) {
            return [];
        }
        $log = [];
        try {
            $deadline = microtime(true) + ($budget ?? (float) config('hyperketab.campaigns.budget', 45));
            foreach (Campaign::query()->due()->orderBy('scheduled_at')->orderBy('id')->get() as $campaign) {
                if (microtime(true) >= $deadline) {
                    break;
                }
                $log[] = $this->step($campaign, $deadline);
            }
        } finally {
            $lock->release();
        }

        return array_values(array_filter($log));
    }

    public function step(Campaign $c, float $deadline): ?string
    {
        if ($c->status === 'scheduled' && ! $this->start($c)) {
            return "#{$c->id} {$c->status}: {$c->note}";
        }
        $batch = max(1, min((int) config('hyperketab.campaigns.batch', 200), BulkSms::MAX_PER_CALL));

        while ($c->send_push && microtime(true) < $deadline && $this->stillSending($c)) {
            $rows = $c->recipientRows()->where('push_status', 'pending')->orderBy('id')->limit($batch)->get();
            if ($rows->isEmpty()) {
                break;
            }
            $this->pushBatch($c, $rows);
        }

        $smsWaiting = false;
        if ($c->send_sms) {
            if (! BulkSms::withinHours()) {
                $smsWaiting = $c->recipientRows()->where('sms_status', 'pending')->exists();
            }
            while (! $smsWaiting && microtime(true) < $deadline && $this->stillSending($c)) {
                $rows = $c->recipientRows()->where('sms_status', 'pending')->orderBy('id')->limit($batch)->get();
                if ($rows->isEmpty()) {
                    break;
                }
                if (! $this->smsBatch($c, $rows)) {
                    break;
                }
            }
        }

        $c->refreshCounts();
        if (! $this->stillSending($c)) {
            return "#{$c->id} stopped ({$c->status})";
        }
        $pending = $c->recipientRows()->where(fn ($q) => $q->where('push_status', 'pending')->orWhere('sms_status', 'pending'))->exists();
        if (! $pending) {
            $c->forceFill(['status' => 'sent', 'finished_at' => now()])->save();
        } elseif ($smsWaiting && ! $c->recipientRows()->where('push_status', 'pending')->exists()) {
            [$from] = BulkSms::hours();
            $note = 'پیامک‌ها از ساعت '.Fa::digits($from).' به وقت تهران ارسال می‌شوند.';
            if ($c->note !== $note) {
                $c->forceFill(['note' => $note])->save();
            }
        }

        return "#{$c->id} {$c->status}: {$c->recipients} customers · push {$c->push_sent} sent / {$c->push_failed} failed / {$c->push_none} bell only · sms {$c->sms_sent} sent / {$c->sms_failed} failed";
    }

    /** Writes the audience into the send log. false = the campaign cannot go out (status failed, note says why). */
    public function start(Campaign $c): bool
    {
        if (! $c->send_push && ! $c->send_sms) {
            return $this->fail($c, 'هیچ روش ارسالی انتخاب نشده است.');
        }
        if ($c->send_sms && ($problem = $this->sms->problem())) {
            return $this->fail($c, $problem);
        }
        if ($c->send_sms && trim((string) $c->sms_text) === '') {
            return $this->fail($c, 'متن پیامک خالی است.');
        }
        $query = $this->audience->query($c->segment, (array) $c->segment_params);
        if ($c->send_sms) {
            $max = (int) config('hyperketab.campaigns.sms_max', 1000);
            $phones = (clone $query)->whereNotNull('phone')->where('phone', 'like', '09%')->distinct()->count('phone');
            if ($phones > $max) {
                return $this->fail($c, 'این گروه '.Fa::number($phones).' شماره موبایل دارد؛ سقف پیامک هر ارسال '.Fa::number($max).' شماره است (HK_SMS_CAMPAIGN_MAX).');
            }
        }

        // one row per customer; a mobile number shared by two accounts gets one SMS
        $seen = [];
        $now = now();
        $query->select(['id', 'phone'])->chunkById(1000, function (Collection $customers) use ($c, &$seen, $now) {
            $rows = [];
            foreach ($customers as $customer) {
                $phone = Phone::normalize($customer->phone);
                $sms = null;
                if ($c->send_sms) {
                    $sms = $phone && ! isset($seen[$phone]) ? 'pending' : 'skipped';
                    if ($phone) {
                        $seen[$phone] = true;
                    }
                }
                $rows[] = [
                    'campaign_id' => $c->id, 'customer_id' => $customer->id, 'phone' => $phone,
                    'push_status' => $c->send_push ? 'pending' : null, 'sms_status' => $sms,
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            CampaignRecipient::query()->insertOrIgnore($rows);
        });

        $c->forceFill(['status' => 'sending', 'started_at' => $now, 'note' => null])->save();
        $c->refreshCounts();

        return true;
    }

    /** One push batch: every app of these customers; the result is per customer (sent if any device got it). */
    private function pushBatch(Campaign $c, Collection $rows): void
    {
        $tokens = PushToken::query()->whereIn('customer_id', $rows->pluck('customer_id'))->get();
        $results = $tokens->isEmpty() ? [] : $this->push->send($tokens, $c->title, $c->body, $this->data($c));
        $byCustomer = $tokens->groupBy('customer_id');
        $firstError = null;

        foreach ($rows as $row) {
            $mine = $byCustomer->get($row->customer_id, collect());
            if ($mine->isEmpty()) {
                $row->update(['push_status' => 'none']);

                continue;
            }
            $outcomes = $mine->map(fn (PushToken $t) => $results[$t->id] ?? ['status' => 'failed', 'error' => 'no result']);
            $sent = $outcomes->where('status', 'sent')->count();
            $error = $outcomes->firstWhere('status', '!=', 'sent')['error'] ?? null;
            $firstError ??= $sent ? null : $error;
            $row->update([
                // every app of this customer was uninstalled: like having none (the bell still has it)
                'push_status' => $sent ? 'sent' : ($outcomes->every(fn ($o) => $o['status'] === 'dead') ? 'none' : 'failed'),
                'push_devices' => $sent,
                'error' => $sent ? null : ($error ? mb_substr($error, 0, 255) : null),
            ]);
        }
        if ($firstError && $c->note === null) {
            $c->forceFill(['note' => mb_substr($firstError, 0, 500)])->save();
        }
    }

    /** One panel call. false = it failed: the campaign's remaining SMS are stopped (never retried, may be charged). */
    private function smsBatch(Campaign $c, Collection $rows): bool
    {
        $res = $this->sms->send($rows->pluck('phone')->all(), (string) $c->sms_text);
        CampaignRecipient::query()->whereKey($rows->modelKeys())->update($res['ok']
            ? ['sms_status' => 'sent', 'sms_message_id' => $res['id'] ? mb_substr($res['id'], 0, 40) : null, 'updated_at' => now()]
            : ['sms_status' => 'failed', 'error' => mb_substr((string) $res['error'], 0, 255), 'updated_at' => now()]);
        if ($res['ok']) {
            return true;
        }
        $c->recipientRows()->where('sms_status', 'pending')
            ->update(['sms_status' => 'failed', 'error' => 'متوقف شد بعد از خطای پنل پیامک', 'updated_at' => now()]);
        $c->forceFill(['note' => mb_substr('ارسال پیامک متوقف شد: '.$res['error'], 0, 500)])->save();

        return false;
    }

    /**
     * «ارسال آزمایشی»: the message to one customer only, right away — not counted, not in their bell.
     *
     * @return array{push: int, devices: int, sms: ?bool, error: ?string}
     */
    public function test(Campaign $c, Customer $customer, bool $withSms): array
    {
        $tokens = $customer->pushTokens()->get();
        $results = $tokens->isEmpty() ? [] : $this->push->send($tokens, $c->title, $c->body, $this->data($c));
        $sent = count(array_filter($results, fn ($r) => $r['status'] === 'sent'));
        $error = collect($results)->firstWhere('status', '!=', 'sent')['error'] ?? null;
        $sms = null;
        if ($withSms) {
            $phone = Phone::normalize($customer->phone);
            if (! $phone) {
                $error ??= 'این مشتری شماره موبایل ندارد.';
                $sms = false;
            } else {
                $res = $this->sms->send([$phone], (string) ($c->sms_text ?: $c->body));
                $sms = $res['ok'];
                $error = $res['ok'] ? $error : $res['error'];
            }
        }

        return ['push' => $sent, 'devices' => $tokens->count(), 'sms' => $sms, 'error' => $error];
    }

    /** @return array<string, string> */
    private function data(Campaign $c): array
    {
        $c->loadMissing('category');

        return ['cid' => (string) $c->id] + $c->linkData();
    }

    /** the admin may press «توقف ارسال» while a run is busy: checked before every batch */
    private function stillSending(Campaign $c): bool
    {
        $status = Campaign::query()->whereKey($c->id)->value('status');
        if ($status !== $c->status) {
            $c->setRawAttributes(['status' => $status] + $c->getAttributes(), true);
        }

        return $status === 'sending';
    }

    private function fail(Campaign $c, string $why): bool
    {
        $c->forceFill(['status' => 'failed', 'note' => $why, 'finished_at' => now()])->save();

        return false;
    }
}
