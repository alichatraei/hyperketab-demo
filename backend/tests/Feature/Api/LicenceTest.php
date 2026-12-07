<?php

namespace Tests\Feature\Api;

use App\Models\Book;
use App\Models\Device;
use App\Models\Entitlement;
use App\Models\Order;
use App\Services\ReaderCrypto;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

class LicenceTest extends ApiTestCase
{
    private const READER_FIELDS = ['bookId', 'title', 'userId', 'phone', 'orderId', 'device', 'devicesUsed', 'devicesMax', 'expiresAt', 'offlineDays', 'allowTextMode', 'allowCopy', 'allowPrint', 'mode', 'key'];

    private function ebook(): Book
    {
        $book = $this->book(['ebook' => 30000]);
        $format = $book->formats->first();
        $crypto = app(ReaderCrypto::class);
        $crypto->encryptBytes($format, "%PDF-1.4\nthe whole book");
        $crypto->encryptSampleUpload($format, UploadedFile::fake()->createWithContent('sample.pdf', "%PDF-1.4\nfirst pages"));

        return $book->fresh('formats');
    }

    private function licence(Book $book, string $device, array $body = [], string $name = 'iPhone'): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => $device, 'X-Device-Name' => rawurlencode($name), 'X-Platform' => 'ios'])
            ->postJson("/api/v1/license/{$book->id}", $body);
    }

    public function test_owner_gets_the_full_key_in_the_readers_licence_shape(): void
    {
        $customer = $this->signIn($this->customer('09121234567'));
        $book = $this->ebook();
        $order = Order::create(['number' => 'HK-248192', 'customer_id' => $customer->id, 'status' => 'delivered', 'items' => [], 'subtotal' => 0, 'total' => 0, 'pay_method' => 'wallet']);
        Entitlement::create(['customer_id' => $customer->id, 'book_id' => $book->id, 'format' => 'ebook', 'order_id' => $order->id]);

        $res = $this->licence($book, 'dev-1', name: 'آیفون من · PWA')->assertOk();
        $this->assertSame(self::READER_FIELDS, array_keys($res->json()));
        $res->assertJson([
            'bookId' => (string) $book->id,
            'title' => $book->title,
            'userId' => 'HK-'.$customer->wp_user_id,
            'phone' => '۰۹۱۲•••۴۵۶۷',
            'orderId' => 'HK-248192',
            'device' => 'آیفون من · PWA', // X-Device-Name arrives URL-encoded
            'devicesUsed' => 1,
            'devicesMax' => 3,
            'offlineDays' => 30,
            'allowTextMode' => true,
            'allowCopy' => false,
            'allowPrint' => false,
            'mode' => 'file',
            'key' => app(ReaderCrypto::class)->key($book->formats->first()),
        ]);
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), strtotime($res->json('expiresAt')), 5);
        $this->assertStringEndsWith('Z', $res->json('expiresAt'));

        // the encrypted file: full for the owner
        $env = $this->getJson("/api/v1/files/{$book->id}")->assertOk()->assertHeader('Content-Type', 'application/json')->streamedContent();
        $this->assertSame('AES-256-GCM', json_decode($env, true)['alg']);
    }

    public function test_owners_keep_reading_an_edition_taken_off_sale(): void
    {
        $customer = $this->signIn($this->customer());
        $book = $this->ebook();
        Entitlement::create(['customer_id' => $customer->id, 'book_id' => $book->id, 'format' => 'ebook']);
        $book->formats->first()->update(['is_active' => false]);

        $this->licence($book, 'dev-1')->assertOk()->assertJsonPath('key', app(ReaderCrypto::class)->key($book->formats->first()->fresh()));
        $this->getJson("/api/v1/files/{$book->id}")->assertOk();

        // everyone else: gone, sample included
        $this->signIn($this->customer('09129998877'));
        $this->licence($book, 'dev-2', ['sample' => true])->assertNotFound();
        $this->licence($book, 'dev-2')->assertNotFound();
    }

    public function test_non_owner_only_ever_gets_the_sample_key(): void
    {
        $this->signIn($this->customer());
        $book = $this->ebook();
        $format = $book->formats->first();
        $crypto = app(ReaderCrypto::class);

        $this->licence($book, 'dev-1')->assertForbidden()
            ->assertJson(['message' => 'برای خواندن کامل این کتاب ابتدا آن را بخرید. نمونه رایگان در دسترس است.']);

        $res = $this->licence($book, 'dev-1', ['sample' => true])->assertOk();
        $this->assertSame($crypto->sampleKey($format), $res->json('key'));
        $this->assertNotSame($crypto->key($format), $res->json('key'));
        $this->assertNull($res->json('orderId'));
        $this->assertSame(0, Device::count()); // samples do not take a device slot

        $this->getJson("/api/v1/files/{$book->id}")->assertForbidden();
        $sample = json_decode($this->getJson("/api/v1/files/{$book->id}?sample=1")->assertOk()->streamedContent(), true);
        $this->assertSame((string) $book->id, $sample['aad']);
    }

    public function test_a_fourth_device_is_refused_until_one_is_removed(): void
    {
        $customer = $this->signIn($this->customer());
        $book = $this->ebook();
        Entitlement::create(['customer_id' => $customer->id, 'book_id' => $book->id, 'format' => 'ebook']);

        foreach (['dev-1', 'dev-2', 'dev-3'] as $i => $d) {
            $this->licence($book, $d)->assertOk()->assertJsonPath('devicesUsed', $i + 1);
        }
        $this->licence($book, 'dev-1')->assertOk()->assertJsonPath('devicesUsed', 3); // a known device is fine
        $this->licence($book, 'dev-4')->assertForbidden()
            ->assertJsonPath('code', 'device_limit')
            ->assertJson(['message' => 'حساب شما روی حداکثر ۳ دستگاه فعال است. برای خواندن روی این دستگاه، یکی از دستگاه‌های قبلی را از «دستگاه‌های فعال» حذف کنید.']);
        $this->flushHeaders()->postJson("/api/v1/license/{$book->id}")->assertStatus(422); // no device id

        $devices = $this->withHeaders(['X-Device-Id' => 'dev-2'])->getJson('/api/v1/devices')->assertOk()->assertJsonCount(3, 'data');
        $this->assertCount(1, array_filter($devices->json('data'), fn ($d) => $d['current']));
        $first = Device::where('device_id', 'dev-1')->first();
        $this->deleteJson("/api/v1/devices/{$first->id}")->assertOk();
        $this->assertNotNull($first->fresh()->revoked_at);

        $this->licence($book, 'dev-4')->assertOk()->assertJsonPath('devicesUsed', 3);
    }
}
