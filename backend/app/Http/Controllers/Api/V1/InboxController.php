<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The app's bell: the «پیام‌های گروهی» (push channel) this customer was sent, also when the push itself never reached
 * a phone (notifications off, no app with a token). Tapping one reports the open.
 */
class InboxController extends Controller
{
    /**
     * GET /me/notifications → {items: [{id: "c12", at: ms, title, body, data: {cid, link?, id?, cat?}, opened}]},
     * newest first, the last 30 days. `data` is the same object a push carries.
     */
    public function index(Request $request): JsonResponse
    {
        $rows = CampaignRecipient::query()
            ->where('customer_id', $request->user()->id)
            ->whereIn('push_status', ['sent', 'failed', 'none'])
            ->where('created_at', '>=', now()->subDays((int) config('hyperketab.campaigns.inbox_days', 30)))
            ->with('campaign.category:id,name')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json(['items' => $rows->filter(fn (CampaignRecipient $r) => $r->campaign !== null)->map(fn (CampaignRecipient $r) => [
            'id' => 'c'.$r->campaign_id,
            'at' => ($r->campaign->started_at ?? $r->created_at)->getTimestampMs(),
            'title' => $r->campaign->title,
            'body' => $r->campaign->body,
            'data' => ['cid' => (string) $r->campaign_id] + $r->campaign->linkData(),
            'opened' => $r->opened_at !== null,
        ])->values()]);
    }

    /** POST /me/notifications/{campaign}/opened — once per customer (the campaign's «باز شده» count). */
    public function opened(Request $request, int $campaign): JsonResponse
    {
        $updated = CampaignRecipient::query()
            ->where('campaign_id', $campaign)->where('customer_id', $request->user()->id)->whereNull('opened_at')
            ->update(['opened_at' => now(), 'updated_at' => now()]);
        if ($updated) {
            Campaign::query()->whereKey($campaign)->increment('push_opened');
        }

        return response()->json(['ok' => true]);
    }
}
