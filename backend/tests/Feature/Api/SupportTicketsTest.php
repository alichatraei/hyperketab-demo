<?php

namespace Tests\Feature\Api;

use App\Models\Order;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Services\Tickets\TicketService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/** «تیکت‌های پشتیبانی» in the app: open, list, read, reply, close, files, the badge and the bell. */
class SupportTicketsTest extends ApiTestCase
{
    public function test_needs_a_signed_in_customer(): void
    {
        $this->getJson('/api/v1/support/tickets')->assertUnauthorized();
        $this->getJson('/api/v1/support/summary')->assertUnauthorized();
        $this->postJson('/api/v1/support/tickets', ['subject' => 'سلام دنیا', 'body' => 'متن به اندازه کافی بلند'])->assertUnauthorized();
        $this->getJson('/api/v1/support/tickets/1')->assertUnauthorized();
        $this->postJson('/api/v1/support/tickets/1/messages', ['body' => 'سلام'])->assertUnauthorized();
        $this->postJson('/api/v1/support/tickets/1/close')->assertUnauthorized();
    }

    public function test_opens_a_ticket_with_a_category_an_order_a_book_and_a_screenshot(): void
    {
        $kian = $this->signIn($this->customer());
        $book = $this->book();
        $order = $this->order($kian, 'HK-248193');
        $other = $this->order($this->customer('09351112233'), 'HK-999999');

        $res = $this->post('/api/v1/support/tickets', [
            'subject' => '  کتاب   در کتابخانه نیست ',
            'body' => "سلام،\nبعد از خرید، کتاب در کتابخانه نیامد.",
            'category' => 'order',
            'order' => $order->number,
            'book_id' => $book->id,
            'attachment' => UploadedFile::fake()->image('رسید پرداخت.png', 300, 200),
        ], ['Accept' => 'application/json'])->assertCreated();

        $res->assertJsonPath('ticket.subject', 'کتاب در کتابخانه نیست')
            ->assertJsonPath('ticket.category', 'order')
            ->assertJsonPath('ticket.status', 'open')
            ->assertJsonPath('ticket.priority', 'normal')
            ->assertJsonPath('ticket.order', 'HK-248193')
            ->assertJsonPath('ticket.book.id', (string) $book->id)
            ->assertJsonPath('ticket.unread', 0)
            ->assertJsonPath('ticket.messages.0.from', 'customer')
            ->assertJsonPath('ticket.messages.0.body', "سلام،\nبعد از خرید، کتاب در کتابخانه نیامد.")
            ->assertJsonPath('ticket.messages.0.attachment.name', 'رسید پرداخت.png')
            ->assertJsonPath('ticket.messages.0.attachment.mime', 'image/png')
            ->assertJsonPath('ticket.messages.0.attachment.image', true);
        $this->assertSame((string) Ticket::first()->id, $res->json('id'));

        $message = TicketMessage::first();
        $this->assertMatchesRegularExpression('#^tickets/\d+/[0-9a-z]{26}\.png$#', $message->attachment_path);
        Storage::disk('local')->assertExists($message->attachment_path);

        // the file: only through its signed URL, whoever asks
        $url = $res->json('ticket.messages.0.attachment.url');
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->getJson("/api/v1/support-files/{$message->id}")->assertForbidden()->assertJsonPath('code', 'link_expired');
        $this->travel(61)->minutes();
        $this->getJson($url)->assertForbidden();
        $this->travelBack();

        // someone else's order number is not linked
        $this->postJson('/api/v1/support/tickets', ['subject' => 'سفارش دیگری', 'body' => 'این سفارش من نیست، ببینید.', 'order' => $other->number])
            ->assertCreated()->assertJsonPath('ticket.order', null)->assertJsonPath('ticket.category', 'other');
    }

    public function test_the_old_app_payload_still_works(): void
    {
        $this->signIn($this->customer());
        $this->postJson('/api/v1/support/tickets', ['subject' => 'مشکل در پرداخت', 'body' => 'پول کم شد ولی سفارش ثبت نشد.'])
            ->assertCreated()->assertJsonStructure(['id', 'message']);
        $this->assertSame('other', Ticket::first()->category);
        $this->assertSame('پول کم شد ولی سفارش ثبت نشد.', TicketMessage::first()->body);
    }

    public function test_validation(): void
    {
        $this->signIn($this->customer());
        $ok = ['subject' => 'کتاب باز نمی‌شود', 'body' => 'هر بار که باز می‌کنم بسته می‌شود.'];

        $this->postJson('/api/v1/support/tickets', ['subject' => 'س'] + $ok)->assertUnprocessable()->assertJsonPath('message', 'موضوع تیکت کوتاه است.');
        $this->postJson('/api/v1/support/tickets', ['body' => 'کوتاه'] + $ok)->assertUnprocessable();
        $this->postJson('/api/v1/support/tickets', ['category' => 'refund'] + $ok)->assertUnprocessable();
        $this->post('/api/v1/support/tickets', $ok + ['attachment' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('message', 'فقط تصویر (JPG، PNG، WebP) یا PDF را می‌توانید پیوست کنید.');
        // a renamed file is judged by its content
        $this->post('/api/v1/support/tickets', $ok + ['attachment' => UploadedFile::fake()->createWithContent('photo.jpg', '<html><script>alert(1)</script></html>')], ['Accept' => 'application/json'])
            ->assertUnprocessable();
        $this->post('/api/v1/support/tickets', $ok + ['attachment' => UploadedFile::fake()->create('big.pdf', TicketService::maxKb() + 1, 'application/pdf')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonPath('message', 'حجم فایل پیوست حداکثر ۴ مگابایت است.');
        $this->assertSame(0, Ticket::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_lists_reads_replies_and_closes_own_tickets_only(): void
    {
        $kian = $this->signIn($this->customer());
        $older = $this->ticketFor($kian, 'قدیمی', now()->subDays(3));
        $ticket = $this->ticketFor($kian, 'کتاب صوتی پخش نمی‌شود', now()->subHour());
        $staff = User::factory()->super()->create();
        $this->withoutDefer();
        app(TicketService::class)->staffReply($ticket, $staff, 'لطفاً نسخه اپ را بگویید.', status: 'waiting');
        $sara = $this->customer('09351112233');
        $hers = $this->ticketFor($sara, 'مال سارا');

        $this->getJson('/api/v1/support/tickets')->assertOk()
            ->assertJsonCount(2, 'items')
            ->assertJsonPath('items.0.id', (string) $ticket->id)
            ->assertJsonPath('items.0.status', 'waiting')
            ->assertJsonPath('items.0.unread', 1)
            ->assertJsonPath('items.0.last.from', 'staff')
            ->assertJsonPath('items.0.last.text', 'لطفاً نسخه اپ را بگویید.')
            ->assertJsonPath('items.1.id', (string) $older->id)
            ->assertJsonMissingPath('items.0.messages');
        $this->getJson('/api/v1/support/summary')->assertOk()->assertExactJson(['unread' => 1, 'answered' => 1, 'open' => 1]);

        // the bell has the reply until the ticket is opened
        $this->getJson('/api/v1/me/notifications')->assertOk()
            ->assertJsonPath('items.0.id', 'tm'.$ticket->messages()->where('author', 'staff')->value('id'))
            ->assertJsonPath('items.0.data.link', 'ticket')
            ->assertJsonPath('items.0.data.id', (string) $ticket->id)
            ->assertJsonPath('items.0.opened', false);

        $this->getJson("/api/v1/support/tickets/{$ticket->id}")->assertOk()
            ->assertJsonCount(2, 'ticket.messages')
            ->assertJsonPath('ticket.messages.0.seen', true)       // staff read it before replying
            ->assertJsonPath('ticket.messages.1.from', 'staff')
            ->assertJsonPath('ticket.messages.1.body', 'لطفاً نسخه اپ را بگویید.');
        $this->getJson('/api/v1/support/summary')->assertExactJson(['unread' => 0, 'answered' => 1, 'open' => 1]);
        $this->getJson('/api/v1/me/notifications')->assertJsonPath('items.0.opened', true);

        // reply: text, or only a file
        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => 'نسخه ۱٫۰٫۳'])->assertCreated()
            ->assertJsonPath('ticket.status', 'open')
            ->assertJsonPath('ticket.messages.2.body', 'نسخه ۱٫۰٫۳')
            ->assertJsonPath('ticket.messages.2.seen', false);
        $this->post("/api/v1/support/tickets/{$ticket->id}/messages", ['attachment' => UploadedFile::fake()->createWithContent('رسید.pdf', "%PDF-1.4\n%test\n")], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('ticket.messages.3.body', '')
            ->assertJsonPath('ticket.messages.3.attachment.image', false)
            ->assertJsonPath('ticket.last.text', 'فایل پیوست');
        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => ''])->assertUnprocessable()
            ->assertJsonPath('message', 'متن پیام را بنویسید یا فایلی پیوست کنید.');

        // close, then writing again opens it
        $this->postJson("/api/v1/support/tickets/{$ticket->id}/close")->assertOk()->assertJsonPath('ticket.status', 'closed');
        $this->assertNotNull($ticket->fresh()->closed_at);
        $this->postJson("/api/v1/support/tickets/{$ticket->id}/messages", ['body' => 'هنوز درست نشده'])->assertCreated()->assertJsonPath('ticket.status', 'open');
        $this->assertNull($ticket->fresh()->closed_at);

        // someone else's ticket does not exist for this customer
        $this->getJson("/api/v1/support/tickets/{$hers->id}")->assertNotFound();
        $this->postJson("/api/v1/support/tickets/{$hers->id}/messages", ['body' => 'سلام'])->assertNotFound();
        $this->postJson("/api/v1/support/tickets/{$hers->id}/close")->assertNotFound();
        $this->assertSame('open', $hers->fresh()->status);
    }

    public function test_limits_open_tickets_and_the_pace_of_new_ones(): void
    {
        $kian = $this->signIn($this->customer());
        $body = ['body' => 'متن پیام به اندازه کافی بلند.'];
        config(['hyperketab.tickets.max_open' => 2]);
        $this->postJson('/api/v1/support/tickets', ['subject' => 'تیکت یکم'] + $body)->assertCreated();
        $this->postJson('/api/v1/support/tickets', ['subject' => 'تیکت دوم'] + $body)->assertCreated();
        $this->postJson('/api/v1/support/tickets', ['subject' => 'تیکت سوم'] + $body)->assertUnprocessable()
            ->assertJsonPath('code', 'too_many_open')
            ->assertJsonPath('message', 'تیکت‌های باز شما به ۲ رسیده است. لطفاً در همان تیکت‌ها ادامه دهید یا منتظر پاسخ بمانید.');

        // closed ones do not count; but six requests an hour at most
        Ticket::query()->update(['status' => 'closed']);
        config(['hyperketab.tickets.max_open' => 10]);
        foreach (['چهارم', 'پنجم', 'ششم'] as $n) {
            $this->postJson('/api/v1/support/tickets', ['subject' => "تیکت {$n}"] + $body)->assertCreated();
        }
        $this->postJson('/api/v1/support/tickets', ['subject' => 'تیکت هفتم'] + $body)->assertStatus(429);
        $this->assertSame(5, Ticket::where('customer_id', $kian->id)->count());
    }

    private function order($customer, string $number): Order
    {
        return Order::create([
            'number' => $number, 'customer_id' => $customer->id, 'status' => 'paid', 'items' => [],
            'subtotal' => 100000, 'total' => 100000, 'pay_method' => 'wallet', 'paid_at' => now(),
        ]);
    }

    private function ticketFor($customer, string $subject, $at = null): Ticket
    {
        $at ??= now();
        $ticket = Ticket::create(['customer_id' => $customer->id, 'subject' => $subject, 'last_message_at' => $at]);
        $ticket->messages()->create(['author' => 'customer', 'body' => 'متن '.$subject, 'created_at' => $at]);

        return $ticket;
    }
}
