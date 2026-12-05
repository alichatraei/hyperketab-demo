<?php

namespace Tests\Feature\Api;

use App\Models\Book;
use App\Models\Device;
use App\Models\Entitlement;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;

class AudioTest extends ApiTestCase
{
    /** An audiobook with 3 chapter files, a chapter still without a file and (optionally) a free sample. */
    private function audiobook(bool $sample = true): Book
    {
        $book = $this->book(['audio' => [48000, null, ['sample_sec' => 120]]], ready: false);
        $format = $book->formats->first();
        $disk = Storage::disk('local');
        foreach ([3 => 'سوم', 1 => 'اول', 2 => 'دوم'] as $n => $name) {
            $path = "audio/{$book->id}/{$format->id}/{$n}.mp3";
            $disk->put($path, "ID3 chapter {$n} ".str_repeat('♪', 50));
            $format->chapters()->create(['sort' => $n, 'title' => "فصل {$name}", 'duration_sec' => 900 + $n, 'file_path' => $path]);
        }
        $format->chapters()->create(['sort' => 4, 'title' => 'فصل چهارم', 'duration_sec' => 600]); // no file yet
        if ($sample) {
            $disk->put("audio/{$book->id}/sample.m4a", 'sample audio bytes');
            $format->forceFill(['sample_path' => "audio/{$book->id}/sample.m4a"])->save();
        }

        return $book->fresh('formats');
    }

    private function own(Book $book, $customer): void
    {
        Entitlement::create(['customer_id' => $customer->id, 'book_id' => $book->id, 'format' => 'audio']);
    }

    private function playlist(Book $book, string $device = 'dev-1'): TestResponse
    {
        return $this->withHeaders(['X-Device-Id' => $device, 'X-Device-Name' => rawurlencode('گوشی من'), 'X-Platform' => 'android'])
            ->getJson("/api/v1/audio/{$book->id}");
    }

    public function test_owner_gets_every_chapter_and_streams_it_with_range_support(): void
    {
        $customer = $this->signIn($this->customer());
        $book = $this->audiobook();
        $this->own($book, $customer);

        $res = $this->playlist($book)->assertOk();
        $this->assertSame(['owned', 'sampleSec', 'expiresAt', 'chapters'], array_keys($res->json()));
        $res->assertJsonPath('owned', true)->assertJsonPath('sampleSec', null)->assertJsonCount(3, 'chapters');
        $this->assertEqualsWithDelta(now()->addHours(6)->getTimestampMs(), $res->json('expiresAt'), 2000);
        $chapters = $res->json('chapters');
        $this->assertContains($chapters[0]['ext'], ['mp3', 'm4a', 'mp4', 'aac', 'ogg', 'wav'], 'chapters carry a file extension for offline copies');
        $this->assertSame([1, 2, 3], array_column($chapters, 'n'));
        $this->assertSame(['فصل اول', 'فصل دوم', 'فصل سوم'], array_column($chapters, 'title')); // sort order
        $this->assertSame([901, 902, 903], array_column($chapters, 'sec'));
        foreach ($chapters as $c) {
            $this->assertMatchesRegularExpression('#^'.preg_quote(url('/api/v1/audio-files/'), '#').'/\d+\?expires=\d+&signature=[0-9a-f]+$#', $c['url']);
        }
        $this->assertSame(1, Device::where('customer_id', $customer->id)->where('device_id', 'dev-1')->where('name', 'گوشی من')->count());

        // the player fetches it without the bearer token
        $bytes = 'ID3 chapter 1 '.str_repeat('♪', 50);
        $file = $this->flushHeaders()->get($chapters[0]['url'])->assertOk()
            ->assertHeader('Content-Type', 'audio/mpeg')
            ->assertHeader('Accept-Ranges', 'bytes')
            ->assertHeader('Content-Length', (string) strlen($bytes));
        $this->assertSame($bytes, $file->streamedContent());
        $this->assertStringContainsString('private', $file->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=21600', $file->headers->get('Cache-Control'));

        $part = $this->get($chapters[0]['url'], ['Range' => 'bytes=4-10'])->assertStatus(206)
            ->assertHeader('Content-Range', 'bytes 4-10/'.strlen($bytes));
        $this->assertSame('chapter', $part->streamedContent());

        // a missing file is a 404, not an error page
        Storage::disk('local')->delete("audio/{$book->id}/{$book->formats->first()->id}/2.mp3");
        $this->get($chapters[1]['url'])->assertNotFound()->assertJsonStructure(['message']);
    }

    public function test_tampered_or_expired_links_are_refused(): void
    {
        $customer = $this->signIn($this->customer());
        $book = $this->audiobook();
        $this->own($book, $customer);
        [$first, $second] = $this->playlist($book)->assertOk()->json('chapters');
        $this->flushHeaders();

        $this->get(str_replace('signature=', 'signature=0', $first['url']))->assertForbidden()->assertJsonPath('code', 'link_expired');
        // another chapter with the first one's signature
        $secondId = (int) preg_replace('#^.*/audio-files/(\d+)\?.*$#', '$1', $second['url']);
        $this->get(preg_replace('#audio-files/\d+#', "audio-files/{$secondId}", $first['url']))->assertForbidden();
        $this->get(strtok($first['url'], '?'))->assertForbidden(); // unsigned

        $this->travel(6)->hours();
        $this->travel(1)->minutes();
        $this->get($first['url'])->assertForbidden()
            ->assertJson(['message' => 'لینک فایل منقضی شده یا نامعتبر است. دوباره تلاش کنید.']);
    }

    public function test_non_owner_gets_only_the_free_sample(): void
    {
        $this->signIn($this->customer());
        $book = $this->audiobook();
        $format = $book->formats->first();

        $res = $this->playlist($book)->assertOk()
            ->assertJsonPath('owned', false)
            ->assertJsonPath('sampleSec', 120)
            ->assertJsonCount(1, 'chapters')
            ->assertJsonPath('chapters.0.n', 1)
            ->assertJsonPath('chapters.0.title', 'نمونه رایگان')
            ->assertJsonPath('chapters.0.sec', 120);
        $this->assertStringNotContainsString('audio-files', $res->getContent());
        $url = $res->json('chapters.0.url');
        $this->assertStringStartsWith(url("/api/v1/audio-sample/{$format->id}").'?expires=', $url);
        $this->assertSame(0, Device::count()); // the sample takes no device slot

        $file = $this->flushHeaders()->get($url)->assertOk()->assertHeader('Content-Type', 'audio/mp4');
        $this->assertSame('sample audio bytes', $file->streamedContent());

        // a signed sample link never serves another kind of edition's sample (ebook samples are encrypted envelopes)
        $ebook = $this->book(['ebook' => 30000])->formats->first();
        $ebook->forceFill(['sample_path' => 'books/x.sample.enc.json'])->save();
        Storage::disk('local')->put('books/x.sample.enc.json', '{}');
        $this->get(URL::temporarySignedRoute('audio.sample', now()->addHour(), ['format' => $ebook->id], absolute: false))->assertNotFound();
    }

    public function test_missing_audio_sample_or_files_are_404(): void
    {
        $customer = $this->signIn($this->customer());

        $this->playlist($this->audiobook(sample: false))->assertNotFound()->assertExactJson(['message' => 'این کتاب نمونه صوتی ندارد.']);
        $this->playlist($this->book(['ebook' => 30000]))->assertNotFound()->assertExactJson(['message' => 'این کتاب نسخه صوتی ندارد.']);

        $empty = $this->book(['audio' => 40000], ready: false); // owned (e.g. bought before), chapters not uploaded
        $this->own($empty, $customer);
        $this->playlist($empty)->assertNotFound()->assertExactJson(['message' => 'فایل‌های صوتی این کتاب هنوز آماده نیست.']);

        $this->flushHeaders()->getJson("/api/v1/audio/{$empty->id}")->assertStatus(422); // no device id
        $this->assertSame(0, Device::count());
    }

    public function test_a_fourth_device_is_refused(): void
    {
        $customer = $this->signIn($this->customer());
        $book = $this->audiobook();
        $this->own($book, $customer);

        foreach (['dev-1', 'dev-2', 'dev-3', 'dev-1'] as $d) {
            $this->playlist($book, $d)->assertOk();
        }
        $this->playlist($book, 'dev-4')->assertForbidden()
            ->assertJsonPath('code', 'device_limit')
            ->assertJsonPath('devicesMax', 3)
            ->assertJsonMissingPath('chapters');
        $this->assertSame(3, Device::active()->count());
    }

    public function test_a_revoked_device_is_refused_until_it_signs_in_again(): void
    {
        $customer = $this->customer();
        $book = $this->audiobook();
        $this->own($book, $customer);
        $oldToken = $customer->createToken('device:dev-1')->plainTextToken;
        $device = Device::create(['customer_id' => $customer->id, 'device_id' => 'dev-1', 'name' => 'Pixel', 'platform' => 'android', 'last_seen_at' => now()]);

        $this->travel(1)->minutes();
        $device->update(['revoked_at' => now()]); // e.g. «لغو دسترسی» in the admin panel

        $this->withToken($oldToken)->playlist($book)->assertForbidden()
            ->assertJsonPath('code', 'device_revoked')
            ->assertJsonMissingPath('chapters');
        $this->assertNotNull($device->fresh()->revoked_at);

        // a new sign-in on that device brings it back (there is a free slot)
        $this->travel(1)->minutes();
        $newToken = $customer->createToken('device:dev-1')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withToken($newToken)->playlist($book)->assertOk()->assertJsonCount(3, 'chapters');
        $this->assertNull($device->fresh()->revoked_at);
    }
}
