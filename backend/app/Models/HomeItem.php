<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * One entry of the app's home screen («صفحه اصلی اپ» in the panels): a slide of the top slider, or a banner /
 * a category's book row in one of the in-scroll slots. Shown while active and inside its date window.
 */
class HomeItem extends Model
{
    /** where on the home screen, top to bottom (the app draws the slots between its own sections) */
    public const PLACEMENTS = [
        'slider' => 'اسلایدر بالای صفحه',
        'slot1' => 'جایگاه ۱ · بعد از دسته‌بندی‌ها',
        'slot2' => 'جایگاه ۲ · بعد از پرفروش‌های هفته',
        'slot3' => 'جایگاه ۳ · بعد از کتاب‌های صوتی',
        'slot4' => 'جایگاه ۴ · انتهای صفحه',
    ];

    public const SLOTS = ['slot1', 'slot2', 'slot3', 'slot4'];

    public const KINDS = [
        'banner' => 'بنر تصویری',
        'books' => 'ردیف کتاب‌های یک دسته',
    ];

    public const LINKS = [
        'book' => 'یک کتاب',
        'category' => 'یک دسته‌بندی',
        'url' => 'یک صفحه وب',
        'none' => 'بدون لینک',
    ];

    protected $fillable = ['placement', 'kind', 'title', 'image_path', 'link_type', 'book_id', 'category_id', 'url', 'starts_at', 'ends_at', 'sort', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'sort' => 'integer', 'image_w' => 'integer', 'image_h' => 'integer'];

    protected static function booted(): void
    {
        static::saving(function (HomeItem $item) {
            // the slider takes banners only; a book row has no picture or link of its own (it opens its category)
            if ($item->placement === 'slider' || ! isset(self::KINDS[$item->kind])) {
                $item->kind = 'banner';
            }
            if ($item->kind === 'books') {
                $item->fill(['image_path' => null, 'link_type' => 'none', 'book_id' => null, 'url' => null]);
            } else {
                $link = isset(self::LINKS[$item->link_type]) ? $item->link_type : 'none';
                $item->link_type = $link;
                if ($link !== 'book') {
                    $item->book_id = null;
                }
                if ($link !== 'category') {
                    $item->category_id = null;
                }
                if ($link !== 'url') {
                    $item->url = null;
                }
            }
            if ($item->isDirty('image_path')) {
                [$item->image_w, $item->image_h] = self::dimensions($item->image_path);
            }
        });

        // uploads belong to one item: drop the old picture when it is replaced or the item is deleted
        static::updated(function (HomeItem $item) {
            if ($item->wasChanged('image_path')) {
                self::forget($item->getOriginal('image_path'));
            }
        });
        static::deleted(fn (HomeItem $item) => self::forget($item->image_path));
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** active and inside its date window right now */
    public function scopeLive($q)
    {
        $now = now();

        return $q->where('is_active', true)
            ->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($w) => $w->whereNull('ends_at')->orWhere('ends_at', '>', $now));
    }

    /** same rule as scopeLive(), for a loaded row */
    public function isLive(): bool
    {
        $now = now();

        return $this->is_active
            && (! $this->starts_at || $this->starts_at->lte($now))
            && (! $this->ends_at || $this->ends_at->gt($now));
    }

    /** @return array{0: ?int, 1: ?int} */
    private static function dimensions(?string $path): array
    {
        $disk = Storage::disk('public');
        if (! $path || ! $disk->exists($path)) {
            return [null, null];
        }
        $size = @getimagesize($disk->path($path));

        return $size ? [min($size[0], 65535), min($size[1], 65535)] : [null, null];
    }

    private static function forget(?string $path): void
    {
        if ($path && ! self::query()->where('image_path', $path)->exists()) {
            Storage::disk('public')->delete($path);
        }
    }
}
