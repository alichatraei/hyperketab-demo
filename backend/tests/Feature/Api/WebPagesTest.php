<?php

namespace Tests\Feature\Api;

use App\Models\Book;
use App\Models\Customer;
use App\Models\Device;
use App\Models\Entitlement;
use App\Models\Order;
use App\Services\ReaderCrypto;
use App\Services\ReaderPages;
use App\Support\Pdf\PdfPageExtractor;
use App\Support\Pdf\PdfParser;
use App\Support\Pdf\PdfStream;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\PdfFixture;

/**
 * The web reader: no key and no whole file, only pages fetched one at a time, each a vector PDF stamped with the
 * reader's account (ReaderPages). The native app keeps its offline whole-file licence.
 */
class WebPagesTest extends ApiTestCase
{
    private function ebook(bool $prepare = true): Book
    {
        $book = $this->book(['ebook' => 30000]);
        $format = $book->formats->first();
        $crypto = app(ReaderCrypto::class);
        $crypto->encryptBytes($format, PdfFixture::classic(3));
        $crypto->encryptSampleBytes($format, PdfFixture::classic(1));
        if ($prepare) {
            $this->assertSame(['full' => 3, 'sample' => 1], app(ReaderPages::class)->prepare($format));
        }

        return $book->fresh('formats');
    }

    private function owner(Book $book, string $phone = '09121234567'): Customer
    {
        $customer = $this->signIn($this->customer($phone));
        $order = Order::create(['number' => 'HK-248192', 'customer_id' => $customer->id, 'status' => 'delivered', 'items' => [], 'subtotal' => 0, 'total' => 0, 'pay_method' => 'wallet']);
        Entitlement::create(['customer_id' => $customer->id, 'book_id' => $book->id, 'format' => 'ebook', 'order_id' => $order->id]);

        return $customer;
    }

    private function web(string $device = 'web-1'): static
    {
        return $this->withHeaders(['X-Device-Id' => $device, 'X-Device-Name' => 'Chrome', 'X-Platform' => 'web']);
    }

    /** The watermark form's content of a stamped page. */
    private function stamp(TestResponse $res): string
    {
        $pdf = new PdfParser($res->getContent());
        $form = $pdf->object(PdfPageExtractor::WATERMARK_OBJ);
        $this->assertInstanceOf(PdfStream::class, $form);

        return $pdf->decode($form);
    }

    public function test_the_web_licence_has_no_key_and_the_whole_phone_number(): void
    {
        $book = $this->ebook();
        $customer = $this->owner($book);

        $res = $this->web()->postJson("/api/v1/license/{$book->id}")->assertOk();
        $this->assertArrayNotHasKey('key', $res->json());
        $res->assertJson([
            'userId' => 'HK-'.$customer->wp_user_id,
            'phone' => '۰۹۱۲۱۲۳۴۵۶۷',
            'orderId' => 'HK-248192',
            'mode' => 'pages',
            'pageCount' => 3,
            'allowTextMode' => false,
            'devicesUsed' => 1,
        ]);
        $this->web()->postJson("/api/v1/license/{$book->id}", ['sample' => true])->assertOk()->assertJsonPath('pageCount', 1);

        // a browser cannot pretend to be the app: it sends Origin
        $this->withHeaders(['X-Device-Id' => 'web-1', 'X-Platform' => 'android', 'Origin' => 'https://app.example'])
            ->postJson("/api/v1/license/{$book->id}")->assertOk()->assertJsonPath('mode', 'pages')->assertJsonMissingPath('key');

        // the native app is unchanged
        $this->flushHeaders()->withHeaders(['X-Device-Id' => 'phone-1', 'X-Platform' => 'android'])->postJson("/api/v1/license/{$book->id}")
            ->assertOk()->assertJsonPath('mode', 'file')->assertJsonPath('phone', '۰۹۱۲•••۴۵۶۷')
            ->assertJsonPath('key', app(ReaderCrypto::class)->key($book->formats->first()));
    }

    public function test_the_web_app_never_gets_the_encrypted_file(): void
    {
        $book = $this->ebook();
        $this->owner($book);

        foreach (['', '?sample=1'] as $q) {
            $this->web()->getJson("/api/v1/files/{$book->id}{$q}")->assertForbidden()->assertJsonPath('code', 'web_pages_only');
            $this->flushHeaders()->withHeaders(['Origin' => 'https://app.example'])->getJson("/api/v1/files/{$book->id}{$q}")->assertForbidden();
        }
        $this->flushHeaders()->withHeaders(['X-Platform' => 'android'])->getJson("/api/v1/files/{$book->id}")->assertOk();
    }

    public function test_a_token_issued_to_the_web_app_stays_a_web_token(): void
    {
        $book = $this->ebook();
        $customer = $this->owner($book);
        $token = $customer->createToken('device:web-1', ['web'])->plainTextToken;
        $this->app['auth']->forgetGuards();

        $this->withToken($token)->withHeaders(['X-Device-Id' => 'web-1', 'X-Platform' => 'android'])
            ->postJson("/api/v1/license/{$book->id}")->assertOk()->assertJsonPath('mode', 'pages');
        $this->withToken($token)->withHeaders(['X-Platform' => 'android'])->getJson("/api/v1/files/{$book->id}")->assertForbidden();
    }

    public function test_signing_in_from_the_web_app_issues_a_web_token(): void
    {
        $signIn = function (array $headers): array {
            $this->flushHeaders()->postJson('/api/v1/auth/otp', ['phone' => '09121234567'])->assertOk();
            $token = $this->withHeaders($headers)
                ->postJson('/api/v1/auth/verify', ['phone' => '09121234567', 'code' => $this->sms->sent['09121234567']])
                ->assertOk()->json('token');

            return PersonalAccessToken::findToken($token)->abilities;
        };

        $this->assertSame(['web'], $signIn(['X-Platform' => 'web', 'X-Device-Id' => 'web-1']));
        $this->assertSame(['web'], $signIn(['X-Platform' => 'ios', 'Origin' => 'https://app.example']));
        $this->assertSame(['*'], $signIn(['X-Platform' => 'android', 'X-Device-Id' => 'phone-1']));
    }

    public function test_owners_get_each_page_stamped_with_their_account(): void
    {
        $book = $this->ebook();
        $customer = $this->owner($book);

        $res = $this->web()->get("/api/v1/pages/{$book->id}/2")->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith('%PDF-', $res->getContent());
        $page = new PdfParser($res->getContent());
        $this->assertCount(1, $page->pages());
        $stamp = $this->stamp($res);
        $this->assertStringContainsString("(HK-{$customer->wp_user_id} \xB7 09121234567) Tj", $stamp);
        $this->assertStringContainsString("Personal copy \xB7 HK-{$customer->wp_user_id} \xB7 09121234567 \xB7 Order HK-248192", $stamp);
        $this->assertSame(1, Device::where('customer_id', $customer->id)->active()->count());

        $this->web()->get("/api/v1/pages/{$book->id}/4")->assertNotFound();
        $this->web()->get("/api/v1/pages/{$book->id}/0")->assertNotFound();
    }

    public function test_others_only_get_the_sample_pages(): void
    {
        $book = $this->ebook();
        $customer = $this->signIn($this->customer('09129998877'));

        $this->web()->get("/api/v1/pages/{$book->id}/1")->assertForbidden();
        $res = $this->web()->get("/api/v1/pages/{$book->id}/1?sample=1")->assertOk();
        $this->assertStringContainsString("Free sample \xB7 HK-{$customer->wp_user_id} \xB7 09129998877", $this->stamp($res));
        $this->web()->get("/api/v1/pages/{$book->id}/2?sample=1")->assertNotFound();
        $this->assertSame(0, Device::count()); // samples do not take a device slot
    }

    public function test_pages_respect_the_device_limit(): void
    {
        $book = $this->ebook();
        $customer = $this->owner($book);
        foreach (['a', 'b', 'c'] as $d) {
            Device::create(['customer_id' => $customer->id, 'device_id' => $d, 'last_seen_at' => now()]);
        }

        $this->web('d')->get("/api/v1/pages/{$book->id}/1")->assertForbidden()->assertJsonPath('code', 'device_limit');
        $this->web('a')->get("/api/v1/pages/{$book->id}/1")->assertOk();
        $this->flushHeaders()->withHeaders(['X-Platform' => 'web'])->get("/api/v1/pages/{$book->id}/1")->assertStatus(422); // no device id
    }

    public function test_pages_wait_for_their_build_and_a_new_file_replaces_them(): void
    {
        $book = $this->ebook(prepare: false);
        $this->owner($book);
        $format = $book->formats->first();
        $this->assertSame('pending', $format->pages_status);

        $this->web()->postJson("/api/v1/license/{$book->id}")->assertNotFound()->assertJsonPath('code', 'pages_pending');
        $this->web()->get("/api/v1/pages/{$book->id}/1")->assertNotFound();

        $this->artisan('hk:prepare-pages')->expectsOutputToContain("book {$book->id}: 3 pages, sample 1")->assertSuccessful();
        $format->refresh();
        $this->assertSame('ready', $format->pages_status);
        $oldDir = $format->pages['full']['dir'];
        $this->assertCount(3, Storage::disk('local')->files($oldDir));
        $this->assertStringNotContainsString('Page 1', Storage::disk('local')->get($oldDir.'/1.bin')); // encrypted at rest

        // a new file: the previous pages are served until the new ones are built, then deleted
        app(ReaderCrypto::class)->encryptBytes($format, PdfFixture::classic(5));
        $this->assertSame('pending', $format->fresh()->pages_status);
        $this->web()->postJson("/api/v1/license/{$book->id}")->assertOk()->assertJsonPath('pageCount', 3);

        $this->artisan('hk:prepare-pages')->assertSuccessful();
        $format->refresh();
        $this->assertSame(5, $format->pages['full']['count']);
        $this->assertFalse(Storage::disk('local')->directoryExists($oldDir));
        $this->web()->get("/api/v1/pages/{$book->id}/5")->assertOk();
    }

    public function test_files_that_cannot_be_split_are_reported_to_the_admin(): void
    {
        $epub = $this->book(['ebook' => 30000])->formats->first();
        app(ReaderCrypto::class)->encryptBytes($epub, "PK\x03\x04 an epub", 'epub');
        $locked = $this->book(['ebook' => 30000])->formats->first();
        app(ReaderCrypto::class)->encryptBytes($locked, PdfFixture::encrypted());

        $this->artisan('hk:prepare-pages')->assertSuccessful();

        $this->assertSame('failed', $epub->fresh()->pages_status);
        $this->assertStringContainsString('EPUB', $epub->fresh()->pages_error);
        $this->assertSame('failed', $locked->fresh()->pages_status);
        $this->assertStringContainsString('رمز', $locked->fresh()->pages_error);
        $this->assertSame([], Storage::disk('local')->allFiles('pages'));

        $this->owner($locked->book);
        $this->web()->postJson("/api/v1/license/{$locked->book_id}")->assertNotFound()->assertJsonPath('code', 'pages_unavailable');
    }

    public function test_a_build_that_died_is_tried_again_and_then_given_up(): void
    {
        $format = $this->ebook(prepare: false)->formats->first();
        $format->forceFill(['pages_status' => 'working', 'pages_started_at' => now()->subHour(), 'pages_attempts' => 1])->save();

        $this->artisan('hk:prepare-pages')->assertSuccessful();
        $this->assertSame('ready', $format->fresh()->pages_status);

        $format->refresh()->forceFill(['pages_status' => 'working', 'pages_started_at' => now()->subHour(), 'pages_attempts' => ReaderPages::MAX_ATTEMPTS])->save();
        $this->artisan('hk:prepare-pages')->assertSuccessful();
        $this->assertSame('failed', $format->fresh()->pages_status);

        // the earlier pages stay in use
        $this->owner($format->book);
        $this->web()->get("/api/v1/pages/{$format->book_id}/3")->assertOk();
    }
}
