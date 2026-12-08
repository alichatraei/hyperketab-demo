<?php

namespace Tests\Feature\Api;

use App\Filament\Shared\Resources\HomeItems\Pages\ManageHomeItems;
use App\Models\Category;
use App\Models\HomeItem;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

/** GET /api/v1/home — the admin-managed slider and in-scroll slots of the app's home screen. */
class HomeTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function image(int $w, int $h): string
    {
        return UploadedFile::fake()->image('b.jpg', $w, $h)->store('home', 'public');
    }

    public function test_empty_home(): void
    {
        $res = $this->getJson('/api/v1/home')->assertOk()->assertExactJson([
            'slider' => [],
            'slots' => ['slot1' => [], 'slot2' => [], 'slot3' => [], 'slot4' => []],
        ]);
        $this->assertStringContainsString('public', $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=60', $res->headers->get('Cache-Control'));
    }

    public function test_live_items_in_order_with_their_links(): void
    {
        $book = $this->book();
        $draft = $this->book(attrs: ['status' => 'draft']);
        $novel = Category::where('slug', 'novel')->firstOrFail();
        $slide = $this->image(1600, 800);

        $toBook = HomeItem::create(['placement' => 'slider', 'image_path' => $slide, 'title' => 'یلدا', 'link_type' => 'book', 'book_id' => $book->id, 'sort' => 2]);
        $toCat = HomeItem::create(['placement' => 'slider', 'image_path' => $this->image(1600, 800), 'link_type' => 'category', 'category_id' => $novel->id, 'sort' => 1,
            'ends_at' => now()->addDay()]);
        // not shown: ended, not started yet, switched off, its book is not on sale in the app
        HomeItem::create(['placement' => 'slider', 'image_path' => $this->image(10, 5), 'ends_at' => now()->subMinute()]);
        HomeItem::create(['placement' => 'slider', 'image_path' => $this->image(10, 5), 'starts_at' => now()->addHour()]);
        HomeItem::create(['placement' => 'slider', 'image_path' => $this->image(10, 5), 'is_active' => false]);
        HomeItem::create(['placement' => 'slider', 'image_path' => $this->image(10, 5), 'link_type' => 'book', 'book_id' => $draft->id]);

        $row = HomeItem::create(['placement' => 'slot1', 'kind' => 'books', 'category_id' => $novel->id, 'starts_at' => now()->subHour()]);
        $wide = HomeItem::create(['placement' => 'slot3', 'image_path' => $this->image(1500, 500), 'title' => 'سایت', 'link_type' => 'url', 'url' => 'https://hyperketab.com/blog']);
        $plain = HomeItem::create(['placement' => 'slot3', 'kind' => 'banner', 'image_path' => $this->image(1200, 1200), 'link_type' => 'none', 'sort' => 5]);

        $this->getJson('/api/v1/home')->assertOk()->assertExactJson([
            'slider' => [
                ['id' => (string) $toCat->id, 'image' => Storage::disk('public')->url($toCat->image_path), 'title' => null,
                    'link' => ['type' => 'category', 'id' => (string) $novel->id, 'name' => 'رمان'], 'until' => $toCat->ends_at->toIso8601String()],
                ['id' => (string) $toBook->id, 'image' => Storage::disk('public')->url($slide), 'title' => 'یلدا',
                    'link' => ['type' => 'book', 'id' => (string) $book->id], 'until' => null],
            ],
            'slots' => [
                'slot1' => [['id' => (string) $row->id, 'kind' => 'books', 'title' => 'رمان', 'category' => ['id' => (string) $novel->id, 'name' => 'رمان'], 'until' => null]],
                'slot2' => [],
                'slot3' => [
                    ['id' => (string) $wide->id, 'kind' => 'banner', 'image' => Storage::disk('public')->url($wide->image_path), 'ratio' => 3, 'title' => 'سایت',
                        'link' => ['type' => 'url', 'url' => 'https://hyperketab.com/blog'], 'until' => null],
                    ['id' => (string) $plain->id, 'kind' => 'banner', 'image' => Storage::disk('public')->url($plain->image_path), 'ratio' => 1, 'title' => null, 'link' => null, 'until' => null],
                ],
                'slot4' => [],
            ],
        ]);

        // the book leaves the app → its slide goes; the category is deleted → its slide and the row go
        $book->update(['status' => 'draft']);
        $novel->books()->update(['category_id' => null]);
        $novel->delete();
        $this->getJson('/api/v1/home')->assertOk()->assertJsonPath('slider', [])->assertJsonPath('slots.slot1', [])->assertJsonCount(2, 'slots.slot3');
    }

    public function test_the_model_keeps_items_consistent_and_cleans_up_pictures(): void
    {
        $novel = Category::create(['name' => 'رمان', 'slug' => 'novel', 'icon_key' => 'novel']);
        $first = $this->image(1500, 500);

        // the slider only takes banners; a banner keeps only the link it uses; its picture size is recorded
        $slide = HomeItem::create(['placement' => 'slider', 'kind' => 'books', 'image_path' => $first, 'link_type' => 'url', 'url' => 'https://hyperketab.com', 'category_id' => $novel->id]);
        $this->assertSame('banner', $slide->kind);
        $this->assertNull($slide->category_id);
        $this->assertSame([1500, 500], [$slide->image_w, $slide->image_h]);

        // a book row has no picture or link of its own
        $row = HomeItem::create(['placement' => 'slot2', 'kind' => 'books', 'image_path' => $this->image(10, 10), 'link_type' => 'url', 'url' => 'https://x.test', 'category_id' => $novel->id]);
        $this->assertSame(['books', null, 'none', null, $novel->id], [$row->kind, $row->image_path, $row->link_type, $row->url, $row->category_id]);

        // a replaced picture and a deleted item's picture are removed from the disk
        $second = $this->image(800, 400);
        $slide->update(['image_path' => $second]);
        Storage::disk('public')->assertMissing($first);
        $this->assertSame([800, 400], [$slide->image_w, $slide->image_h]);
        $slide->delete();
        Storage::disk('public')->assertMissing($second);
    }

    public function test_panels_manage_home_items(): void
    {
        $novel = Category::create(['name' => 'رمان', 'slug' => 'novel', 'icon_key' => 'novel']);
        HomeItem::create(['placement' => 'slider', 'image_path' => $this->image(1600, 800), 'title' => 'یلدا', 'link_type' => 'category', 'category_id' => $novel->id]);
        HomeItem::create(['placement' => 'slot2', 'kind' => 'books', 'category_id' => $novel->id, 'starts_at' => now()->addDay()]);

        $this->actingAs(User::factory()->super()->create());
        $this->get('/admin/home-items')->assertOk()->assertSee('اسلایدر بالای صفحه')->assertSee('یلدا')->assertSee('لینک به دسته «رمان»')
            ->assertSee('ردیف کتاب‌های «رمان»')->assertSee('زمان‌بندی‌شده')->assertSee('در حال نمایش');

        $this->actingAs(User::factory()->content()->create());
        $this->get('/content/home-items')->assertOk()->assertSee('بنرها و جایگاه‌ها');

        Filament::setCurrentPanel('content');
        Livewire::test(ManageHomeItems::class)
            ->callAction('create', data: ['placement' => 'slot4', 'kind' => 'books', 'title' => 'رمان‌های تازه', 'category_id' => $novel->id, 'is_active' => true])
            ->assertHasNoFormErrors();
        $this->assertDatabaseHas('home_items', ['placement' => 'slot4', 'kind' => 'books', 'title' => 'رمان‌های تازه', 'category_id' => $novel->id, 'image_path' => null]);

        // a banner needs its picture, and a book link needs a book
        Livewire::test(ManageHomeItems::class)
            ->callAction('create', data: ['placement' => 'slot1', 'kind' => 'banner', 'link_type' => 'book'])
            ->assertHasFormErrors(['image_path' => 'required', 'book_id' => 'required']);
    }
}
