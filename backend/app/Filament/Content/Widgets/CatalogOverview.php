<?php

namespace App\Filament\Content\Widgets;

use App\Filament\Shared\Resources\Books\BookResource;
use App\Filament\Support\Fa;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Category;
use Filament\Support\Icons\Heroicon;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Catalogue numbers on the «مدیریت محتوا» dashboard. */
class CatalogOverview extends StatsOverviewWidget
{
    protected static ?int $sort = 1;

    protected function getColumns(): int|array
    {
        return ['sm' => 2, 'xl' => 4];
    }

    protected function getStats(): array
    {
        $missingFiles = BookFormat::query()->where('type', 'ebook')->whereNull('file_path')->count();

        return [
            Stat::make('کتاب منتشرشده', Fa::number(Book::query()->where('status', 'published')->count()))
                ->descriptionIcon(Heroicon::OutlinedBookOpen)
                ->description('قابل مشاهده در اپ')
                ->color('success')
                ->url(BookResource::getUrl('index')),
            Stat::make('پیش‌نویس', Fa::number(Book::query()->where('status', 'draft')->count()))
                ->description('هنوز منتشر نشده')
                ->descriptionIcon(Heroicon::OutlinedPencilSquare)
                ->color('gray'),
            Stat::make('نسخه الکترونیکی بدون فایل', Fa::number($missingFiles))
                ->description($missingFiles ? 'فایل PDF/EPUB را بارگذاری کنید' : 'همه فایل‌ها بارگذاری شده‌اند')
                ->descriptionIcon(Heroicon::OutlinedExclamationTriangle)
                ->color($missingFiles ? 'warning' : 'success'),
            Stat::make('دسته‌بندی', Fa::number(Category::query()->count()))
                ->descriptionIcon(Heroicon::OutlinedSwatch)
                ->description('دسته‌های اپ')
                ->color('info'),
        ];
    }
}
