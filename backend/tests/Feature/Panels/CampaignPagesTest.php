<?php

namespace Tests\Feature\Panels;

use App\Filament\Admin\Resources\Campaigns\Pages\CreateCampaign;
use App\Filament\Admin\Resources\Campaigns\Pages\EditCampaign;
use App\Filament\Admin\Resources\Campaigns\Pages\ListCampaigns;
use App\Filament\Admin\Resources\Campaigns\Pages\ViewCampaign;
use App\Filament\Admin\Resources\Campaigns\RelationManagers\RecipientsRelationManager;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Category;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\PushFakes;
use Tests\Feature\Api\ApiTestCase;

/** «پیام‌های گروهی» in /admin: compose a draft, test it, send or schedule it, stop it, copy it, read the results. */
class CampaignPagesTest extends ApiTestCase
{
    use PushFakes;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->super()->create();
        $this->actingAs($this->admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_pages_render_and_are_for_super_admins_only(): void
    {
        $book = $this->book();
        $draft = Campaign::create(['title' => 'پیش‌نویس', 'body' => 'متن', 'segment' => 'book_buyers', 'segment_params' => ['book_id' => $book->id], 'send_sms' => true, 'sms_text' => 'سلام']);
        $sent = Campaign::create(['title' => 'ارسال‌شده', 'body' => 'متن', 'segment' => 'all', 'link_type' => 'book', 'book_id' => $book->id]);
        $sent->forceFill(['status' => 'sent', 'started_at' => now(), 'finished_at' => now(), 'recipients' => 1, 'push_sent' => 1])->save();
        CampaignRecipient::create(['campaign_id' => $sent->id, 'customer_id' => $this->customer()->id, 'push_status' => 'sent', 'opened_at' => now()]);

        foreach (['/admin/campaigns', '/admin/campaigns/create', "/admin/campaigns/{$draft->id}", "/admin/campaigns/{$draft->id}/edit", "/admin/campaigns/{$sent->id}"] as $url) {
            $this->get($url)->assertOk();
        }
        $this->get("/admin/campaigns/{$sent->id}")->assertSee('ارسال‌شده')->assertSee('باز شده');
        Livewire::test(RecipientsRelationManager::class, ['ownerRecord' => $sent, 'pageClass' => ViewCampaign::class])
            ->assertCanSeeTableRecords(CampaignRecipient::all())
            ->assertSee('کیان رضایی');
        // a sent campaign is history: no editing
        $this->get("/admin/campaigns/{$sent->id}/edit")->assertForbidden();
        $this->get('/admin/devices')->assertOk()->assertSee('اعلان');

        $this->actingAs(User::factory()->create(['role' => 'content']));
        $this->get('/admin/campaigns')->assertForbidden();
        $this->get('/content/campaigns')->assertNotFound();
    }

    public function test_compose_a_draft_with_a_live_audience_count(): void
    {
        $novel = Category::firstOrCreate(['slug' => 'novel'], ['name' => 'رمان', 'icon_key' => 'novel']);
        $this->customer('09120000001');
        $kian = $this->customer('09120000002');
        $this->fcmToken($kian, 'kian-phone');

        Livewire::test(CreateCampaign::class)
            ->fillForm([
                'title' => 'رمان‌های تازه',
                'body' => 'ده رمان تازه به کتابخانه اضافه شد.',
                'link_type' => 'category',
                'category_id' => $novel->id,
                'send_push' => true,
                'send_sms' => true,
                'sms_text' => 'هایپر کتاب: ده رمان تازه. hyperketab.com',
                'segment' => 'all',
            ])
            ->assertSee('۲ مشتری · ۱ نفر با اعلان روشن · ۲ شماره موبایل ≈ ۲ پیامک')
            ->call('create')
            ->assertHasNoFormErrors();

        $c = Campaign::sole();
        $this->assertSame(['draft', 'category', $novel->id, null, true, true, $this->admin->id], [$c->status, $c->link_type, $c->category_id, $c->book_id, $c->send_push, $c->send_sms, $c->created_by]);
        $this->assertSame(['cid' => (string) $c->id, 'link' => 'category', 'id' => (string) $novel->id, 'cat' => 'رمان'], ['cid' => (string) $c->id] + $c->linkData());

        Livewire::test(CreateCampaign::class)
            ->fillForm(['title' => 'x', 'body' => 'y', 'send_push' => false, 'send_sms' => false, 'segment' => 'all'])
            ->call('create')
            ->assertHasFormErrors(['send_push']);
        Livewire::test(CreateCampaign::class)
            ->fillForm(['title' => 'x', 'body' => 'y', 'segment' => 'inactive', 'segment_params' => ['days' => 0]])
            ->call('create')
            ->assertHasFormErrors(['segment_params.days']);
    }

    public function test_send_now_or_at_a_time_and_stop(): void
    {
        $this->customer();
        $now = Campaign::create(['title' => 'الان', 'body' => 'متن', 'segment' => 'all', 'created_by' => $this->admin->id]);
        Livewire::test(ViewCampaign::class, ['record' => $now->id])
            ->assertActionVisible('send')
            ->callAction('send')
            ->assertNotified('در صف ارسال قرار گرفت');
        $this->assertSame('scheduled', $now->fresh()->status);
        $this->assertTrue($now->fresh()->scheduled_at->lte(now()));

        $later = Campaign::create(['title' => 'بعداً', 'body' => 'متن', 'segment' => 'all', 'scheduled_at' => now()->addDay()]);
        Livewire::test(ViewCampaign::class, ['record' => $later->id])->callAction('send');
        $this->assertSame('scheduled', $later->fresh()->status);
        $this->assertTrue($later->fresh()->scheduled_at->isFuture());

        Livewire::test(ViewCampaign::class, ['record' => $later->id])
            ->assertActionHidden('send')
            ->callAction('cancel')
            ->assertNotified('ارسال لغو شد');
        $this->assertSame('cancelled', $later->fresh()->status);
        $this->artisan('hk:send-campaigns')->assertSuccessful();
        $this->assertSame('sent', $now->fresh()->status);
        $this->assertSame(0, CampaignRecipient::where('campaign_id', $later->id)->count());

        // copy → a new draft with the same message and audience
        Livewire::test(ViewCampaign::class, ['record' => $later->id])->callAction('duplicate');
        $copy = Campaign::latest('id')->first();
        $this->assertSame(['draft', 'بعداً', 'all'], [$copy->status, $copy->title, $copy->segment]);
        Livewire::test(EditCampaign::class, ['record' => $copy->id])
            ->fillForm(['title' => 'بعداً (دوباره)'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('بعداً (دوباره)', $copy->fresh()->title);
    }

    public function test_send_is_refused_when_sms_is_not_possible_or_nobody_matches(): void
    {
        $this->customer();
        config(['hyperketab.sms.driver' => 'safirak', 'hyperketab.campaigns.sms_from' => '']);
        $c = Campaign::create(['title' => 'پیامک', 'body' => 'متن', 'segment' => 'all', 'send_sms' => true, 'sms_text' => 'سلام']);
        Livewire::test(ViewCampaign::class, ['record' => $c->id])->callAction('send')->assertNotified('ارسال ممکن نیست');
        $this->assertSame('draft', $c->fresh()->status);

        $empty = Campaign::create(['title' => 'هیچ‌کس', 'body' => 'متن', 'segment' => 'inactive', 'segment_params' => ['days' => 30]]);
        Livewire::test(ViewCampaign::class, ['record' => $empty->id])->callAction('send')->assertNotified('ارسال ممکن نیست');
        $this->assertSame('draft', $empty->fresh()->status);
    }

    public function test_test_send_goes_to_one_customer_only(): void
    {
        $this->configurePush();
        $this->fakePushServices();
        $kian = $this->customer();
        $this->fcmToken($kian, 'kian-phone');
        $c = Campaign::create(['title' => 'آزمایش', 'body' => 'متن', 'segment' => 'all']);

        Livewire::test(ViewCampaign::class, ['record' => $c->id])
            ->callAction('test', data: ['customer_id' => $kian->id])
            ->assertHasNoActionErrors()
            ->assertNotified('ارسال آزمایشی');

        Http::assertSent(fn ($r) => str_contains($r->url(), 'messages:send') && $r['message']['token'] === 'kian-phone');
        $this->assertSame('draft', $c->fresh()->status);
        $this->assertSame(0, CampaignRecipient::count());
    }

    public function test_list_shows_status_and_results(): void
    {
        $c = Campaign::create(['title' => 'گزارش', 'body' => 'متن', 'segment' => 'inactive', 'segment_params' => ['days' => 45]]);
        $c->forceFill(['status' => 'sent', 'started_at' => now(), 'recipients' => 12, 'push_sent' => 7, 'push_opened' => 3])->save();

        Livewire::test(ListCampaigns::class)
            ->assertCanSeeTableRecords([$c])
            ->assertSee('۴۵ روز یا بیشتر به اپ سر نزده‌اند')
            ->assertSee('۱۲ نفر · اعلان ۷ · باز ۳');
    }
}
