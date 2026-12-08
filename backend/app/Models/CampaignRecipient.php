<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One customer of a campaign: what was sent on each channel, and when the push was opened. Also the app's inbox row. */
class CampaignRecipient extends Model
{
    public const PUSH_STATUSES = ['pending' => 'در صف', 'sent' => 'ارسال شد', 'failed' => 'ناموفق', 'none' => 'بدون دستگاه (فقط صندوق اعلان‌ها)'];

    public const SMS_STATUSES = ['pending' => 'در صف', 'sent' => 'ارسال شد', 'failed' => 'ناموفق', 'skipped' => 'ارسال نشد'];

    public const COLORS = ['pending' => 'gray', 'sent' => 'success', 'failed' => 'danger', 'none' => 'gray', 'skipped' => 'gray'];

    protected $fillable = ['campaign_id', 'customer_id', 'phone', 'push_status', 'push_devices', 'sms_status', 'sms_message_id', 'opened_at', 'error'];

    protected $casts = ['opened_at' => 'datetime', 'push_devices' => 'integer'];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
