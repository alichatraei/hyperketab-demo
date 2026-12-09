<?php

namespace Tests\Feature\Panels;

use App\Filament\Shared\Resources\Tickets\Pages\ListTickets;
use App\Filament\Shared\Resources\Tickets\Pages\ViewTicket;
use App\Filament\Shared\Resources\Tickets\TicketResource;
use App\Models\Customer;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Tickets\ReplyNotifier;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\PushFakes;
use Tests\Feature\Api\ApiTestCase;

/** «تیکت‌های پشتیبانی» in both panels: the lists, the thread, replies (push + optional SMS), status and assignment. */
class TicketsPanelTest extends ApiTestCase
{
    use PushFakes;

    private Customer $kian;

    private Ticket $open;

    private Ticket $answered;

    private Ticket $closed;

    protected function setUp(): void
    {
        parent::setUp();
        $this->kian = $this->customer();
        $this->open = $this->ticket('کتاب باز نمی‌شود', 'open', now()->subMinutes(5));
        $this->answered = $this->ticket('سفارش چاپی کی می‌رسد؟', 'answered', now()->subHours(2));
        $this->closed = $this->ticket('رمز را فراموش کردم', 'closed', now()->subDays(3));
        $this->open->messages()->create(['author' => 'customer', 'body' => 'این هم تصویر خطا', 'attachment_path' => 'tickets/1/screen.png',
            'attachment_name' => 'خطا.png', 'attachment_mime' => 'image/png', 'attachment_size' => 2048]);
        Storage::disk('local')->put('tickets/1/screen.png', "\x89PNG\r\n\x1A\n...");
    }

    public function test_pages_render_in_both_panels_with_the_waiting_count(): void
    {
        $super = User::factory()->super()->create(['name' => 'مدیر']);
        $this->actingAs($super);
        $this->get('/admin/tickets')->assertOk()->assertSee('تیکت‌های پشتیبانی')->assertSee('در انتظار پاسخ')->assertSee('کتاب باز نمی‌شود');
        $page = $this->get("/admin/tickets/{$this->open->id}")->assertOk()
            ->assertSee('کتاب باز نمی‌شود')
            ->assertSee('این هم تصویر خطا')
            ->assertSee('/api/v1/support-files/', false)
            ->assertSee('/admin/customers/'.$this->kian->id, false);
        $this->get($this->srcOf($page->getContent()))->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame('۱', TicketResource::getNavigationBadge());

        $content = User::factory()->content()->create();
        $this->actingAs($content);
        $this->get('/content/tickets')->assertOk()->assertSee('کتاب باز نمی‌شود');
        $this->get("/content/tickets/{$this->open->id}")->assertOk()->assertSee('این هم تصویر خطا')
            ->assertDontSee('/admin/customers/'.$this->kian->id, false);
        $this->get('/admin/tickets')->assertForbidden();
        // opening the ticket marks what the customer wrote as seen
        $this->assertSame(0, $this->open->messages()->whereNull('read_at')->count());
    }

    public function test_list_tabs_and_filters(): void
    {
        $me = User::factory()->content()->create();
        $this->actingAs($me);
        Filament::setCurrentPanel('content');
        $this->answered->update(['assigned_to' => $me->id, 'priority' => 'high']);

        Livewire::test(ListTickets::class)
            ->assertCanSeeTableRecords([$this->open])
            ->assertCanNotSeeTableRecords([$this->answered, $this->closed])
            ->set('activeTab', 'mine')
            ->assertCanSeeTableRecords([$this->answered])
            ->assertCanNotSeeTableRecords([$this->open, $this->closed])
            ->set('activeTab', 'closed')
            ->assertCanSeeTableRecords([$this->closed])
            ->set('activeTab', 'all')
            ->assertCanSeeTableRecords([$this->open, $this->answered, $this->closed])
            ->filterTable('priority', 'high')
            ->assertCanSeeTableRecords([$this->answered])
            ->assertCanNotSeeTableRecords([$this->open, $this->closed])
            ->resetTableFilters()
            ->searchTable('رمز')
            ->assertCanSeeTableRecords([$this->closed])
            ->assertCanNotSeeTableRecords([$this->open]);
    }

    public function test_reply_with_a_file_is_pushed_to_the_customers_apps(): void
    {
        $this->configurePush();
        $this->fakePushServices();
        $this->fcmToken($this->kian, 'fcm-token-of-kian');
        $this->webToken($this->kian, 'https://web.push.apple.com/kian');
        $this->withoutDefer();
        $agent = User::factory()->content()->create(['name' => 'سارا']);
        $this->actingAs($agent);
        Filament::setCurrentPanel('content');

        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->assertActionVisible('reply')
            ->assertActionHidden('reopen')
            ->callAction('reply', data: ['body' => 'لطفاً اپ را به‌روز کنید.', 'attachment' => UploadedFile::fake()->image('راهنما.jpg'), 'status' => 'waiting'])
            ->assertHasNoActionErrors()
            ->assertNotified('پاسخ ارسال شد');

        $ticket = $this->open->fresh();
        $this->assertSame(['waiting', $agent->id], [$ticket->status, $ticket->assigned_to]);
        $reply = $ticket->messages()->where('author', 'staff')->sole();
        $this->assertSame(['لطفاً اپ را به‌روز کنید.', $agent->id, 'image/jpeg', 'راهنما.jpg', 'sent', null],
            [$reply->body, $reply->user_id, $reply->attachment_mime, $reply->attachment_name, $reply->notify_status, $reply->sms_status]);
        Storage::disk('local')->assertExists($reply->attachment_path);

        // one push per app, opening this ticket
        $fcm = Http::recorded(fn (Request $r) => str_contains($r->url(), 'messages:send'));
        $this->assertCount(1, $fcm);
        $data = $fcm->first()[0]['message']['data'];
        $this->assertSame('پاسخ پشتیبانی هایپر کتاب', $data['title']);
        $this->assertSame('«کتاب باز نمی‌شود»: لطفاً اپ را به‌روز کنید.', $data['message']);
        $this->assertSame(['link' => 'ticket', 'id' => (string) $ticket->id, 'mid' => (string) $reply->id], json_decode($data['body'], true));
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_starts_with($r->url(), 'https://web.push.apple.com/kian')));
        // nothing left for the cron
        $this->assertSame([], app(ReplyNotifier::class)->run());
    }

    public function test_reply_needs_text_or_a_file_and_can_close_the_ticket(): void
    {
        $this->withoutDefer();
        $this->actingAs(User::factory()->super()->create());
        Filament::setCurrentPanel('admin');

        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->callAction('reply', data: ['body' => '', 'status' => 'answered'])
            ->assertHasActionErrors(['body' => 'required_without']);
        $this->assertSame(0, $this->open->messages()->where('author', 'staff')->count());

        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->callAction('reply', data: ['body' => 'حل شد؛ دوباره وارد شوید.', 'status' => 'closed'])
            ->assertHasNoActionErrors();
        $this->assertSame('closed', $this->open->fresh()->status);
        $this->assertNotNull($this->open->fresh()->closed_at);
        // no app to push to: the reply waits in the app's bell
        $this->assertSame('none', TicketMessage::where('author', 'staff')->value('notify_status'));
    }

    public function test_sms_is_offered_to_super_admins_and_waits_for_sms_hours(): void
    {
        config(['hyperketab.campaigns.sms_hours' => '8-21']);
        $this->travelTo(now()->setTimezone('Asia/Tehran')->setTime(23, 30)->utc());
        $this->withoutDefer();
        $super = User::factory()->super()->create();

        $this->actingAs(User::factory()->content()->create());
        Filament::setCurrentPanel('content');
        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->mountAction('reply')
            ->assertActionMounted('reply')
            ->assertFormFieldHidden('sms');

        $this->actingAs($super);
        Filament::setCurrentPanel('admin');
        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->callAction('reply', data: ['body' => 'پاسخ داده شد.', 'status' => 'answered', 'sms' => true])
            ->assertHasNoActionErrors();
        $reply = TicketMessage::where('author', 'staff')->sole();
        $this->assertSame('pending', $reply->sms_status);          // 23:30 Tehran: after hours
        $this->assertSame([], app(ReplyNotifier::class)->run());   // nothing to do (and nothing logged) until 08:00

        $this->travelTo(now()->setTimezone('Asia/Tehran')->addDay()->setTime(8, 5)->utc());
        $this->artisan('hk:send-campaigns')->expectsOutputToContain("ticket #{$this->open->id} sms sent")->assertSuccessful();
        $this->assertSame('sent', $reply->fresh()->sms_status);
    }

    public function test_status_priority_category_assignment_close_and_reopen(): void
    {
        $me = User::factory()->super()->create(['name' => 'مدیر']);
        $colleague = User::factory()->content()->create(['name' => 'همکار']);
        $this->actingAs($me);
        Filament::setCurrentPanel('admin');

        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->callAction('details', data: ['status' => 'waiting', 'priority' => 'high', 'category' => 'reading'])
            ->assertNotified('ذخیره شد')
            ->callAction('assign', data: ['assigned_to' => $colleague->id])
            ->assertNotified('به همکار ارجاع شد');
        $this->assertSame(['waiting', 'high', 'reading', $colleague->id],
            array_values($this->open->fresh()->only(['status', 'priority', 'category', 'assigned_to'])));

        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->callAction('close')
            ->assertNotified('تیکت بسته شد');
        $this->assertSame('closed', $this->open->fresh()->status);

        Livewire::test(ViewTicket::class, ['record' => $this->open->id])
            ->assertActionHidden('close')
            ->callAction('reopen');
        $this->assertSame(['open', null], [$this->open->fresh()->status, $this->open->fresh()->closed_at]);
    }

    private function ticket(string $subject, string $status, $at): Ticket
    {
        $ticket = Ticket::create(['customer_id' => $this->kian->id, 'subject' => $subject, 'status' => $status, 'last_message_at' => $at,
            'closed_at' => $status === 'closed' ? $at : null]);
        $ticket->messages()->create(['author' => 'customer', 'body' => 'متن: '.$subject, 'created_at' => $at]);

        return $ticket;
    }

    private function srcOf(string $html): string
    {
        $this->assertMatchesRegularExpression('#<img class="hk-msg__img" src="([^"]+)"#', $html);
        preg_match('#<img class="hk-msg__img" src="([^"]+)"#', $html, $m);

        return html_entity_decode($m[1]);
    }
}
