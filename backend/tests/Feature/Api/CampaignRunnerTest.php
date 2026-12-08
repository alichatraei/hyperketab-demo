<?php

namespace Tests\Feature\Api;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Category;
use App\Models\Entitlement;
use App\Models\Order;
use App\Models\PushToken;
use App\Services\Campaigns\Audience;
use App\Services\Campaigns\Runner;
use App\Services\Push\WebPushCrypto;
use App\Services\Sms\BulkSms;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\PushFakes;

/** hk:send-campaigns: segments, push (FCM + Web Push), campaign SMS, quiet hours, the SMS cap, resuming and stopping. */
class CampaignRunnerTest extends ApiTestCase
{
    use PushFakes;

    protected function setUp(): void
    {
        parent::setUp();
        // 11:00 in Tehran: inside the SMS hours
        Carbon::setTestNow(Carbon::parse('2026-12-08 11:00', 'Asia/Tehran')->utc());
    }

    private function campaign(array $attrs = []): Campaign
    {
        $c = Campaign::create($attrs + ['title' => 'تخفیف یلدا', 'body' => '۳۰٪ تخفیف همه کتاب‌های صوتی', 'segment' => 'all']);
        $c->forceFill(['status' => 'scheduled', 'scheduled_at' => $attrs['scheduled_at'] ?? now()])->save();

        return $c->fresh();
    }

    public function test_segments(): void
    {
        $audience = app(Audience::class);
        $book = $this->book();
        $other = $this->book();
        $novel = Category::where('slug', 'novel')->firstOrFail();
        $ids = fn (string $segment, array $params = []) => $audience->query($segment, $params)->orderBy('id')->pluck('id')->all();

        $ebookBuyer = $this->customer('09120000001');
        Entitlement::create(['customer_id' => $ebookBuyer->id, 'book_id' => $book->id, 'format' => 'ebook']);
        $printBuyer = $this->customer('09120000002');
        $line = ['book_id' => $book->id, 'format' => 'print', 'qty' => 1, 'price' => 1000];
        $order = ['subtotal' => 1000, 'total' => 1000, 'pay_method' => 'wallet'];
        Order::create($order + ['number' => 'HK-1', 'customer_id' => $printBuyer->id, 'status' => 'shipped', 'items' => [$line]]);
        $unpaid = $this->customer('09120000003');
        Order::create($order + ['number' => 'HK-2', 'customer_id' => $unpaid->id, 'status' => 'pending', 'items' => [$line]]);
        $otherBuyer = $this->customer('09120000004');
        Order::create($order + ['number' => 'HK-3', 'customer_id' => $otherBuyer->id, 'status' => 'paid', 'items' => [['book_id' => $other->id] + $line]]);

        $this->assertSame([$ebookBuyer->id, $printBuyer->id, $unpaid->id, $otherBuyer->id], $ids('all'));
        $this->assertSame([$ebookBuyer->id, $printBuyer->id], $ids('book_buyers', ['book_id' => $book->id]));
        $this->assertSame([$ebookBuyer->id, $printBuyer->id, $otherBuyer->id], $ids('category_buyers', ['category_id' => $novel->id]));
        $this->assertSame([], $ids('book_buyers', []));

        $ebookBuyer->forceFill(['cart_items' => [['book_id' => 1, 'format' => 'ebook', 'qty' => 1]], 'cart_updated_at' => now()->subHours(30)])->save();
        $printBuyer->forceFill(['cart_items' => [['book_id' => 1, 'format' => 'ebook', 'qty' => 1]], 'cart_updated_at' => now()->subHour()])->save();
        $this->assertSame([$ebookBuyer->id], $ids('cart', ['hours' => 24]));
        $this->assertSame([$ebookBuyer->id, $printBuyer->id], $ids('cart', ['hours' => 0]));

        // inactive: the last API call, else the last sign-in, else when the account was linked
        $ebookBuyer->forceFill(['last_active_at' => now()->subDays(40), 'last_login_at' => now()->subDays(50)])->save();
        $printBuyer->forceFill(['last_active_at' => now()->subDay(), 'last_login_at' => now()->subDays(50)])->save();
        $unpaid->forceFill(['last_login_at' => now()->subDays(31)])->save();
        $this->assertSame([$ebookBuyer->id, $unpaid->id], $ids('inactive', ['days' => 30]));

        $this->assertSame([$unpaid->id], $ids('customer', ['customer_id' => $unpaid->id]));
        $this->assertSame([], $ids('nonsense'));

        $this->fcmToken($ebookBuyer, 'tok-1');
        $printBuyer->forceFill(['phone' => null])->save();
        $this->assertSame(['customers' => 4, 'push' => 1, 'phones' => 3], $audience->summary('all'));
    }

    public function test_sends_push_to_every_app_of_the_audience_and_keeps_the_bell_for_the_rest(): void
    {
        $this->configurePush();
        $this->fakePushServices(dead: ['dead-token']);
        $book = $this->book();
        $kian = $this->customer('09120000001');
        $sara = $this->customer('09120000002');
        $nobody = $this->customer('09120000003');
        $gone = $this->customer('09120000004');
        $this->fcmToken($kian, 'kian-phone');
        $this->webToken($kian, 'https://web.push.apple.com/kian-iphone');
        $this->webToken($sara, 'https://fcm.googleapis.com/fcm/send/sara-chrome');
        $this->fcmToken($gone, 'dead-token');
        $c = $this->campaign(['link_type' => 'book', 'book_id' => $book->id]);

        $this->artisan('hk:send-campaigns')->expectsOutputToContain("#{$c->id} sent: 4 customers · push 2 sent / 0 failed / 2 bell only")->assertSuccessful();

        $c->refresh();
        $this->assertSame(['sent', 4, 2, 0, 2], [$c->status, $c->recipients, $c->push_sent, $c->push_failed, $c->push_none]);
        $rows = CampaignRecipient::where('campaign_id', $c->id)->get()->keyBy('customer_id');
        $this->assertSame(['sent', 2], [$rows[$kian->id]->push_status, $rows[$kian->id]->push_devices]);
        $this->assertSame('none', $rows[$nobody->id]->push_status);
        $this->assertSame('none', $rows[$gone->id]->push_status);   // its only app was uninstalled
        $this->assertFalse(PushToken::where('token', 'dead-token')->exists());
        $this->assertNull($rows[$kian->id]->sms_status);

        // FCM: data-only message in the shape expo-notifications presents; OAuth with the service account's JWT
        Http::assertSent(function (Request $r) use ($c, $book) {
            if (! str_contains($r->url(), 'messages:send') || $r['message']['token'] !== 'kian-phone') {
                return false;
            }
            $m = $r['message'];

            return $r->hasHeader('Authorization', 'Bearer ya29.test-token') && ! isset($m['notification'])
                && $m['android'] === ['priority' => 'HIGH', 'ttl' => '259200s']
                && $m['data']['title'] === 'تخفیف یلدا' && $m['data']['message'] === '۳۰٪ تخفیف همه کتاب‌های صوتی' && $m['data']['channelId'] === 'default'
                && json_decode($m['data']['body'], true) === ['cid' => (string) $c->id, 'link' => 'book', 'id' => (string) $book->id];
        });
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'oauth2.googleapis.com') && $r['grant_type'] === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
            && count(explode('.', $r['assertion'])) === 3);
        // Web Push: encrypted body + VAPID for the endpoint's origin
        Http::assertSent(function (Request $r) {
            if ($r->url() !== 'https://web.push.apple.com/kian-iphone') {
                return false;
            }
            preg_match('/^vapid t=[\w-]+\.([\w-]+)\.[\w-]+, k=(.+)$/', $r->header('Authorization')[0], $m);

            return $r->header('Content-Encoding')[0] === 'aes128gcm' && $r->header('TTL')[0] === '259200'
                && $m[2] === config('hyperketab.push.vapid_public')
                && json_decode(WebPushCrypto::b64d($m[1]), true)['aud'] === 'https://web.push.apple.com'
                && strlen($r->body()) > 86;
        });
        Http::assertSentCount(1 + 2 + 2); // one OAuth, two FCM, two Web Push

        // nothing left: the next run does nothing
        $this->artisan('hk:send-campaigns')->doesntExpectOutputToContain('campaign')->assertSuccessful();
    }

    public function test_push_failures_are_recorded_and_the_bell_still_has_the_message(): void
    {
        config(['hyperketab.push.fcm_credentials' => '/nowhere/firebase.json']);
        Http::fake();
        $kian = $this->customer();
        $this->fcmToken($kian, 'kian-phone');
        $c = $this->campaign();

        $this->artisan('hk:send-campaigns')->assertSuccessful();

        $c->refresh();
        $this->assertSame(['sent', 1, 0, 1], [$c->status, $c->recipients, $c->push_sent, $c->push_failed]);
        $this->assertStringContainsString('FCM_CREDENTIALS', $c->note);
        $this->assertStringContainsString('FCM_CREDENTIALS', CampaignRecipient::first()->error);
        $this->assertTrue(PushToken::exists()); // not dead, just not sent
        Http::assertNothingSent();

        $this->signIn($kian);
        $this->getJson('/api/v1/me/notifications')->assertJsonCount(1, 'items');
    }

    public function test_campaign_sms_goes_in_batches_on_the_advertising_line_once_per_number(): void
    {
        config(['hyperketab.sms.driver' => 'safirak', 'hyperketab.sms.safirak_token' => 'tok', 'hyperketab.sms.safirak_from' => '21000051112',
            'hyperketab.campaigns.sms_from' => '30005000', 'hyperketab.campaigns.batch' => 2]);
        $this->fakePushServices();
        $a = $this->customer('09120000001');
        $b = $this->customer('09120000002');
        $twin = $this->customer('09120000002'); // two accounts, one number
        $noPhone = $this->customer('09120000004');
        $noPhone->forceFill(['phone' => null])->save();
        $d = $this->customer('09120000005');
        $c = $this->campaign(['send_push' => false, 'send_sms' => true, 'sms_text' => 'هایپر کتاب: تخفیف یلدا hyperketab.com']);

        $this->artisan('hk:send-campaigns')->assertSuccessful();

        $c->refresh();
        $this->assertSame(['sent', 5, 3, 0, 2], [$c->status, $c->recipients, $c->sms_sent, $c->sms_failed, $c->sms_skipped]);
        $sends = Http::recorded(fn (Request $r) => str_contains($r->url(), 'sms/send'))->map(fn ($p) => $p[0]);
        $this->assertCount(2, $sends);
        $this->assertSame(['09120000001', '09120000002'], $sends[0]['recipients']);
        $this->assertSame(['09120000005'], $sends[1]['recipients']);
        $this->assertSame('30005000', $sends[0]['from']);
        $this->assertSame('هایپر کتاب: تخفیف یلدا hyperketab.com', $sends[0]['message']);
        $this->assertSame('8792343', CampaignRecipient::where('customer_id', $a->id)->value('sms_message_id'));
        $this->assertSame('skipped', CampaignRecipient::where('customer_id', $twin->id)->value('sms_status'));
        $this->assertNull(CampaignRecipient::where('customer_id', $b->id)->value('push_status'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'pattern-send'));

        // SMS-only campaigns stay out of the bell
        $this->signIn($a);
        $this->getJson('/api/v1/me/notifications')->assertExactJson(['items' => []]);
    }

    public function test_sms_waits_for_the_allowed_hours_and_push_goes_at_once(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-08 23:30', 'Asia/Tehran')->utc());
        config(['hyperketab.campaigns.sms_hours' => '8-21']);
        $this->configurePush();
        $this->fakePushServices();
        $kian = $this->customer();
        $this->fcmToken($kian, 'kian-phone');
        $c = $this->campaign(['send_sms' => true, 'sms_text' => 'سلام']);

        $this->artisan('hk:send-campaigns')->assertSuccessful();
        $c->refresh();
        $this->assertSame(['sending', 1, 0], [$c->status, $c->push_sent === 1 ? 1 : 0, $c->sms_sent]);
        $this->assertSame('پیامک‌ها از ساعت ۸ به وقت تهران ارسال می‌شوند.', $c->note);

        Carbon::setTestNow(Carbon::parse('2026-12-09 08:01', 'Asia/Tehran')->utc());
        $this->artisan('hk:send-campaigns')->assertSuccessful();
        $c->refresh();
        $this->assertSame(['sent', 1], [$c->status, $c->sms_sent]);
        $this->assertSame(1, Http::recorded(fn (Request $r) => str_contains($r->url(), 'messages:send'))->count());

        $this->assertTrue(BulkSms::withinHours(Carbon::parse('2026-12-09 20:59', 'Asia/Tehran')));
        $this->assertFalse(BulkSms::withinHours(Carbon::parse('2026-12-09 21:00', 'Asia/Tehran')));
        $this->assertFalse(BulkSms::withinHours(Carbon::parse('2026-12-09 07:59', 'Asia/Tehran')));
    }

    public function test_a_failed_sms_call_stops_that_campaigns_sms_without_retrying(): void
    {
        config(['hyperketab.sms.driver' => 'safirak', 'hyperketab.sms.safirak_token' => 'tok', 'hyperketab.campaigns.sms_from' => '30005000', 'hyperketab.campaigns.batch' => 1]);
        Http::fake(['api-payamak.com/*' => Http::response(['return' => ['status' => 22, 'message' => 'اعتبار کافی نیست']])]);
        $this->customer('09120000001');
        $this->customer('09120000002');
        $c = $this->campaign(['send_push' => false, 'send_sms' => true, 'sms_text' => 'سلام']);

        $this->artisan('hk:send-campaigns')->assertSuccessful();
        $this->artisan('hk:send-campaigns')->assertSuccessful();

        $c->refresh();
        $this->assertSame(['sent', 0, 2], [$c->status, $c->sms_sent, $c->sms_failed]);
        $this->assertSame('ارسال پیامک متوقف شد: پنل پیامک: اعتبار کافی نیست (22)', $c->note);
        Http::assertSentCount(1);
    }

    public function test_refuses_sms_above_the_cap_or_without_a_line(): void
    {
        config(['hyperketab.campaigns.sms_max' => 1]);
        $this->customer('09120000001');
        $this->customer('09120000002');
        $c = $this->campaign(['send_sms' => true, 'sms_text' => 'سلام']);

        $this->artisan('hk:send-campaigns')->expectsOutputToContain("#{$c->id} failed")->assertSuccessful();
        $c->refresh();
        $this->assertSame('failed', $c->status);
        $this->assertSame('این گروه ۲ شماره موبایل دارد؛ سقف پیامک هر ارسال ۱ شماره است (HK_SMS_CAMPAIGN_MAX).', $c->note);
        $this->assertSame(0, CampaignRecipient::count());

        config(['hyperketab.sms.driver' => 'safirak', 'hyperketab.campaigns.sms_from' => '', 'hyperketab.campaigns.sms_max' => 10]);
        $d = $this->campaign(['send_sms' => true, 'sms_text' => 'سلام']);
        $this->artisan('hk:send-campaigns')->assertSuccessful();
        $this->assertSame(['failed', 'خط تبلیغاتی پیامک (SAFIRAK_BULK_FROM) در تنظیمات سرور خالی است.'], [$d->fresh()->status, $d->fresh()->note]);
    }

    public function test_waits_for_its_time_resumes_where_it_stopped_and_can_be_stopped(): void
    {
        config(['hyperketab.campaigns.batch' => 2]);
        foreach (range(1, 5) as $i) {
            $this->customer('0912000000'.$i);
        }
        $later = $this->campaign(['scheduled_at' => now()->addHour()]);
        $c = $this->campaign();

        $runner = app(Runner::class);
        // no time left in this run: nothing starts
        $this->artisan('hk:send-campaigns', ['--budget' => 0])->assertSuccessful();
        $this->assertSame('scheduled', $c->fresh()->status);
        // the audience is written, then the run's time is up before the first batch…
        $this->assertTrue($runner->start($c->fresh()));
        $runner->step($c->fresh(), microtime(true));
        $this->assertSame(['sending', 5], [$c->fresh()->status, CampaignRecipient::where('campaign_id', $c->id)->where('push_status', 'pending')->count()]);
        // …and the next run carries on without writing anyone twice
        $this->artisan('hk:send-campaigns')->assertSuccessful();
        $this->assertSame(['sent', 5, 5], [$c->fresh()->status, $c->fresh()->recipients, $c->fresh()->push_none]);
        $this->assertSame('scheduled', $later->fresh()->status);

        $this->travel(61)->minutes();
        $later->refresh();
        $this->assertTrue($runner->start($later));
        $later->forceFill(['status' => 'cancelled'])->save(); // «توقف ارسال» while it was sending
        $this->assertSame('#'.$later->id.' stopped (cancelled)', $runner->step($later->fresh()->forceFill(['status' => 'sending']), microtime(true) + 60));
        $this->assertSame('cancelled', $later->fresh()->status);
        $this->assertSame(5, CampaignRecipient::where('campaign_id', $later->id)->where('push_status', 'pending')->count());
        $this->artisan('hk:send-campaigns')->assertSuccessful();
        $this->assertSame('cancelled', $later->fresh()->status);
    }

    public function test_sms_parts(): void
    {
        $this->assertSame(0, BulkSms::parts(''));
        $this->assertSame(1, BulkSms::parts(str_repeat('ک', 70)));
        $this->assertSame(2, BulkSms::parts(str_repeat('ک', 71)));
        $this->assertSame(3, BulkSms::parts(str_repeat('ک', 135)));
        $this->assertSame(1, BulkSms::parts(str_repeat('a', 160)));
        $this->assertSame(2, BulkSms::parts(str_repeat('a', 161)));
    }
}
