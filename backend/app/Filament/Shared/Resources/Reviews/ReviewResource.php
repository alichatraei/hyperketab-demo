<?php

namespace App\Filament\Shared\Resources\Reviews;

use App\Filament\Shared\Resources\Books\BookResource;
use App\Filament\Shared\Resources\Reviews\Pages\ListReviews;
use App\Filament\Support\Columns;
use App\Filament\Support\Fa;
use App\Filament\Support\Nav;
use App\Models\Review;
use App\Services\ReviewService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * «نظرها»: book reviews written in the app, moderated in both panels. Only approved ones are shown in the app;
 * approving/rejecting recomputes the book's rating (with the website's WooCommerce reviews, which are moderated
 * in WordPress).
 */
class ReviewResource extends Resource
{
    public const STATUSES = ['pending' => 'در انتظار بررسی', 'approved' => 'تأییدشده', 'rejected' => 'ردشده'];

    public const STATUS_COLORS = ['pending' => 'warning', 'approved' => 'success', 'rejected' => 'danger'];

    protected static ?string $model = Review::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static string|UnitEnum|null $navigationGroup = Nav::CATALOG;

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'نظر';

    protected static ?string $pluralModelLabel = 'نظرها';

    protected static bool $isGloballySearchable = false;

    public static function getNavigationBadge(): ?string
    {
        $pending = Review::query()->where('status', 'pending')->count();

        return $pending ? Fa::digits($pending) : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'در انتظار بررسی';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function stars(?int $stars): string
    {
        $stars = max(0, min(5, (int) $stars));

        return str_repeat('★', $stars).str_repeat('☆', 5 - $stars);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextEntry::make('book.title')->label('کتاب'),
                TextEntry::make('name')->label('نام نمایشی'),
                TextEntry::make('stars')->label('امتیاز')->formatStateUsing(fn ($state): string => self::stars($state))->color('warning'),
                TextEntry::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray'),
                TextEntry::make('text')->label('متن')->columnSpanFull()->extraAttributes(['style' => 'white-space: pre-wrap']),
                Columns::dateTimeEntry('created_at', 'ثبت'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('book'))
            ->defaultSort('created_at', 'desc')
            ->description('نظرهای ثبت‌شده در اپ؛ فقط نظرهای تأییدشده در اپ نمایش داده می‌شوند. نظرهای سایت در پیشخوان وردپرس (ووکامرس) بررسی می‌شوند.')
            ->columns([
                TextColumn::make('book.title')
                    ->label('کتاب')
                    ->searchable()
                    ->url(fn (Review $record): ?string => $record->book ? BookResource::getUrl('edit', ['record' => $record->book]) : null),
                TextColumn::make('name')->label('نام')->searchable(),
                TextColumn::make('stars')
                    ->label('امتیاز')
                    ->formatStateUsing(fn ($state): string => self::stars($state))
                    ->color('warning')
                    ->sortable(),
                TextColumn::make('text')
                    ->label('متن')
                    ->limit(80)
                    ->tooltip(fn (Review $record): ?string => mb_strlen($record->text) > 80 ? $record->text : null)
                    ->wrap()
                    ->searchable(),
                TextColumn::make('status')
                    ->label('وضعیت')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => self::STATUS_COLORS[$state] ?? 'gray')
                    ->sortable(),
                Columns::dateTime('created_at', 'تاریخ'),
            ])
            ->filters([
                SelectFilter::make('status')->label('وضعیت')->options(self::STATUSES),
                SelectFilter::make('book')->label('کتاب')->relationship('book', 'title')->searchable(),
            ])
            ->recordActions([
                ViewAction::make()->label('متن کامل')->modalHeading('نظر'),
                self::moderateAction('approve'),
                self::moderateAction('reject'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::moderateBulkAction('approve'),
                    self::moderateBulkAction('reject'),
                ]),
            ]);
    }

    /** @return array{0: string, 1: string, 2: string, 3: Heroicon} status, label, color, icon */
    private static function moderation(string $name): array
    {
        return $name === 'approve'
            ? ['approved', 'تأیید', 'success', Heroicon::OutlinedCheckCircle]
            : ['rejected', 'رد', 'danger', Heroicon::OutlinedXCircle];
    }

    public static function moderateAction(string $name): Action
    {
        [$status, $label, $color, $icon] = self::moderation($name);

        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->visible(fn (Review $record): bool => $record->status !== $status)
            ->action(function (Review $record) use ($status): void {
                app(ReviewService::class)->moderate([$record], $status);
                Notification::make()->success()->title($status === 'approved' ? 'نظر تأیید شد و در اپ نمایش داده می‌شود' : 'نظر رد شد')->send();
            });
    }

    public static function moderateBulkAction(string $name): BulkAction
    {
        [$status, $label, $color, $icon] = self::moderation($name);

        return BulkAction::make($name)
            ->label($label)
            ->icon($icon)
            ->color($color)
            ->requiresConfirmation()
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records) use ($status): void {
                $count = app(ReviewService::class)->moderate($records, $status);
                Notification::make()->success()
                    ->title(Fa::digits($count).' نظر '.($status === 'approved' ? 'تأیید' : 'رد').' شد')
                    ->send();
            });
    }

    public static function getPages(): array
    {
        return [
            'index' => ListReviews::route('/'),
        ];
    }
}
