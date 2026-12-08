<?php

namespace Tests\Feature\Api;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Category;
use App\Models\Device;
use App\Models\PushToken;
use Tests\Concerns\PushFakes;

/** The app side of «پیام‌های گروهی»: push tokens, the bell (inbox), opens, the cart snapshot and last activity. */
class PushApiTest extends ApiTestCase
{
    use PushFakes;

    private const FCM = 'fGq3kV0pS1Gq:APA91bH-test_token.with-dots_0123456789';

    public function test_needs_a_signed_in_customer(): void
    {
        $this->putJson('/api/v1/push/token', ['provider' => 'fcm', 'token' => self::FCM])->assertUnauthorized();
        $this->getJson('/api/v1/me/notifications')->assertUnauthorized();
        $this->putJson('/api/v1/me/cart', ['items' => []])->assertUnauthorized();
    }

    public function test_registers_an_fcm_token_once_per_device_and_follows_the_signed_in_account(): void
    {
        $kian = $this->signIn($this->customer());
        $headers = ['X-Device-Id' => 'dev-a', 'X-Platform' => 'android'];

        $this->putJson('/api/v1/push/token', ['provider' => 'fcm', 'token' => self::FCM], $headers)->assertOk()->assertExactJson(['ok' => true]);
        $this->putJson('/api/v1/push/token', ['provider' => 'fcm', 'token' => self::FCM], $headers)->assertOk();
        $this->assertSame(1, PushToken::count());
        $token = PushToken::first();
        $this->assertSame([$kian->id, 'dev-a', 'fcm', 'android', self::FCM], [$token->customer_id, $token->device_id, $token->provider, $token->platform, $token->token]);

        // the phone got a new FCM token: the old one goes
        $this->putJson('/api/v1/push/token', ['provider' => 'fcm', 'token' => self::FCM.'-new'], $headers)->assertOk();
        $this->assertSame([self::FCM.'-new'], PushToken::pluck('token')->all());

        // another account signs in on the same phone: the token moves to it
        $sara = $this->signIn($this->customer('09351112233'));
        $this->putJson('/api/v1/push/token', ['provider' => 'fcm', 'token' => self::FCM.'-new'], $headers)->assertOk();
        $this->assertSame([$sara->id], PushToken::pluck('customer_id')->all());

        $this->putJson('/api/v1/push/token', ['provider' => 'fcm', 'token' => 'no spaces allowed in a token'])->assertUnprocessable();
        $this->putJson('/api/v1/push/token', ['provider' => 'apns', 'token' => self::FCM])->assertUnprocessable();
    }

    public function test_registers_a_web_push_subscription_by_its_endpoint(): void
    {
        $kian = $this->signIn($this->customer());
        $sub = $this->subscription('https://web.push.apple.com/QGuQ-abc');

        $this->putJson('/api/v1/push/token', ['provider' => 'webpush', 'token' => $sub], ['X-Device-Id' => 'web-1', 'X-Platform' => 'web'])->assertOk();
        // the browser re-subscribed with new keys: same endpoint, same row
        $sub2 = $this->subscription('https://web.push.apple.com/QGuQ-abc');
        $this->putJson('/api/v1/push/token', ['provider' => 'webpush', 'token' => $sub2], ['X-Device-Id' => 'web-1'])->assertOk();

        $this->assertSame(1, PushToken::count());
        $this->assertSame($sub2, PushToken::first()->subscription());
        $this->assertSame('web', PushToken::first()->platform);
        $this->assertSame($kian->id, PushToken::first()->customer_id);

        $this->putJson('/api/v1/push/token', ['provider' => 'webpush', 'token' => ['endpoint' => 'http://insecure.example/x', 'keys' => $sub['keys']]])->assertUnprocessable();
        $this->putJson('/api/v1/push/token', ['provider' => 'webpush', 'token' => ['endpoint' => 'https://web.push.apple.com/x']])->assertUnprocessable();
    }

    public function test_turning_notifications_off_logging_out_or_removing_the_device_stops_pushes(): void
    {
        $kian = $this->signIn($this->customer());
        $this->fcmToken($kian, self::FCM, 'dev-a');
        $this->fcmToken($kian, self::FCM.'2', 'dev-b');
        $this->fcmToken($kian, self::FCM.'3', 'dev-c');

        $this->deleteJson('/api/v1/push/token', [], ['X-Device-Id' => 'dev-a'])->assertOk();
        $this->assertSame(['dev-b', 'dev-c'], PushToken::orderBy('device_id')->pluck('device_id')->all());
        $this->deleteJson('/api/v1/push/token')->assertUnprocessable();

        $this->postJson('/api/v1/auth/logout', [], ['X-Device-Id' => 'dev-b'])->assertOk();
        $this->assertSame(['dev-c'], PushToken::pluck('device_id')->all());

        $this->signIn($kian->fresh());
        $device = Device::create(['customer_id' => $kian->id, 'device_id' => 'dev-c', 'name' => 'Galaxy', 'platform' => 'android']);
        $this->deleteJson("/api/v1/devices/{$device->id}")->assertOk();
        $this->assertSame(0, PushToken::count());
    }

    public function test_the_bell_lists_campaigns_sent_to_the_customer_and_counts_opens_once(): void
    {
        $kian = $this->signIn($this->customer());
        $other = $this->customer('09351112233');
        $book = $this->book();
        $novel = Category::where('slug', 'novel')->firstOrFail();

        $toBook = Campaign::create(['title' => 'تخفیف', 'body' => 'این کتاب را ببینید', 'link_type' => 'book', 'book_id' => $book->id, 'segment' => 'all']);
        $toCat = Campaign::create(['title' => 'رمان‌ها', 'body' => 'تازه‌ها', 'link_type' => 'category', 'category_id' => $novel->id, 'segment' => 'all']);
        $smsOnly = Campaign::create(['title' => 'پیامک', 'body' => '—', 'send_push' => false, 'send_sms' => true, 'sms_text' => 'x', 'segment' => 'all']);
        $queued = Campaign::create(['title' => 'هنوز نرسیده', 'body' => '—', 'segment' => 'all']);
        foreach ([$toBook, $toCat] as $c) {
            $c->forceFill(['status' => 'sent', 'started_at' => now()->subHour()])->save();
        }
        CampaignRecipient::create(['campaign_id' => $toBook->id, 'customer_id' => $kian->id, 'push_status' => 'sent']);
        CampaignRecipient::create(['campaign_id' => $toCat->id, 'customer_id' => $kian->id, 'push_status' => 'none']); // no device: bell only
        CampaignRecipient::create(['campaign_id' => $smsOnly->id, 'customer_id' => $kian->id, 'sms_status' => 'sent']);
        CampaignRecipient::create(['campaign_id' => $queued->id, 'customer_id' => $kian->id, 'push_status' => 'pending']);
        CampaignRecipient::create(['campaign_id' => $toBook->id, 'customer_id' => $other->id, 'push_status' => 'sent']);

        $this->getJson('/api/v1/me/notifications')->assertOk()->assertExactJson(['items' => [
            ['id' => 'c'.$toCat->id, 'at' => $toCat->started_at->getTimestampMs(), 'title' => 'رمان‌ها', 'body' => 'تازه‌ها',
                'data' => ['cid' => (string) $toCat->id, 'link' => 'category', 'id' => (string) $novel->id, 'cat' => 'رمان'], 'opened' => false],
            ['id' => 'c'.$toBook->id, 'at' => $toBook->started_at->getTimestampMs(), 'title' => 'تخفیف', 'body' => 'این کتاب را ببینید',
                'data' => ['cid' => (string) $toBook->id, 'link' => 'book', 'id' => (string) $book->id], 'opened' => false],
        ]]);

        $this->postJson("/api/v1/me/notifications/{$toBook->id}/opened")->assertOk();
        $this->postJson("/api/v1/me/notifications/{$toBook->id}/opened")->assertOk();
        $this->postJson('/api/v1/me/notifications/999999/opened')->assertOk();
        $this->assertSame(1, $toBook->fresh()->push_opened);
        $this->getJson('/api/v1/me/notifications')->assertJsonPath('items.1.opened', true);

        // older than 30 days: gone from the bell
        $this->travel(31)->days();
        $this->getJson('/api/v1/me/notifications')->assertExactJson(['items' => []]);
    }

    public function test_cart_snapshot_keeps_the_time_of_the_last_change(): void
    {
        $kian = $this->signIn($this->customer());
        $items = [['book_id' => 7, 'format' => 'print', 'qty' => 2], ['book_id' => 3, 'format' => 'ebook']];

        $this->putJson('/api/v1/me/cart', ['items' => $items])->assertOk();
        $first = $kian->fresh();
        $this->assertSame([['book_id' => 3, 'format' => 'ebook', 'qty' => 1], ['book_id' => 7, 'format' => 'print', 'qty' => 2]], $first->cart_items);

        // the same cart sent again (every app start) does not reset "untouched since"
        $this->travel(5)->hours();
        $this->putJson('/api/v1/me/cart', ['items' => array_reverse($items)])->assertOk();
        $this->assertEquals($first->cart_updated_at, $kian->fresh()->cart_updated_at);

        $this->putJson('/api/v1/me/cart', ['items' => [['book_id' => 3, 'format' => 'ebook', 'qty' => 1]]])->assertOk();
        $this->assertTrue($kian->fresh()->cart_updated_at->gt($first->cart_updated_at));

        $this->putJson('/api/v1/me/cart', ['items' => []])->assertOk();
        $this->assertNull($kian->fresh()->cart_items);
        $this->assertNull($kian->fresh()->cart_updated_at);

        $this->putJson('/api/v1/me/cart', ['items' => [['book_id' => 3, 'format' => 'summary']]])->assertUnprocessable();
    }

    public function test_api_calls_record_the_last_activity_at_most_hourly(): void
    {
        $kian = $this->signIn($this->customer());
        $this->assertNull($kian->last_active_at);

        $this->getJson('/api/v1/me/notifications')->assertOk();
        $at = $kian->fresh()->last_active_at;
        $this->assertNotNull($at);
        $this->assertEquals($kian->updated_at, $kian->fresh()->updated_at);

        $this->signIn($kian->fresh());
        $this->travel(10)->minutes();
        $this->getJson('/api/v1/me/notifications')->assertOk();
        $this->assertEquals($at, $kian->fresh()->last_active_at);

        $this->signIn($kian->fresh());
        $this->travel(2)->hours();
        $this->getJson('/api/v1/me/notifications')->assertOk();
        $this->assertTrue($kian->fresh()->last_active_at->gt($at));
    }

    public function test_app_config_carries_the_web_push_key(): void
    {
        $this->configurePush(fcm: false);
        $this->getJson('/api/v1/app/config')->assertJsonPath('push.webKey', config('hyperketab.push.vapid_public'));
    }
}
