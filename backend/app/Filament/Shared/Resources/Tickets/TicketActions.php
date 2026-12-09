<?php

namespace App\Filament\Shared\Resources\Tickets;

use App\Exceptions\ApiException;
use App\Models\Ticket;
use App\Models\User;
use App\Services\Sms\BulkSms;
use App\Services\Tickets\TicketService;
use App\Support\Phone;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** «پاسخ», «وضعیت و دسته», «ارجاع», «بستن» / «بازگشایی» on the ticket page (both panels). */
final class TicketActions
{
    public const AFTER_REPLY = ['answered' => 'پاسخ داده شد', 'waiting' => 'منتظر پاسخ مشتری', 'closed' => 'بستن تیکت'];

    public static function reply(): Action
    {
        $mb = intdiv(TicketService::maxKb(), 1024);

        return Action::make('reply')
            ->label('پاسخ')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('primary')
            ->modalHeading(fn (Ticket $record): string => 'پاسخ به «'.$record->subject.'»')
            ->modalDescription('پاسخ در اپ مشتری نمایش داده می‌شود و با اعلان خبردارش می‌کنیم.')
            ->modalSubmitActionLabel('ارسال پاسخ')
            ->modalWidth(Width::TwoExtraLarge)
            ->schema([
                Textarea::make('body')
                    ->label('متن پاسخ')
                    ->rows(6)
                    ->maxLength(5000)
                    ->requiredWithout('attachment')
                    ->validationMessages(['required_without' => 'متن پاسخ را بنویسید یا فایلی پیوست کنید.']),
                FileUpload::make('attachment')
                    ->label('پیوست (اختیاری)')
                    ->storeFiles(false)
                    ->acceptedFileTypes(array_keys(TicketService::FILE_TYPES))
                    ->maxSize(TicketService::maxKb())
                    ->helperText('یک تصویر (JPG، PNG، WebP) یا PDF، حداکثر '.self::fa($mb).' مگابایت.'),
                ToggleButtons::make('status')
                    ->label('وضعیت بعد از ارسال')
                    ->options(self::AFTER_REPLY)
                    ->colors(['answered' => 'success', 'waiting' => 'info', 'closed' => 'gray'])
                    ->default('answered')
                    ->inline()
                    ->required(),
                Toggle::make('sms')
                    ->label('پیامک هم بفرست (هزینه دارد)')
                    ->helperText('یک پیامک کوتاه («به تیکت شما پاسخ دادیم») روی خط پیام‌های گروهی، در ساعت مجاز ارسال پیامک.')
                    ->default(false)
                    ->visible(fn (Ticket $record): bool => self::canSms($record)),
            ])
            ->action(function (Ticket $record, array $data, Action $action): void {
                $file = $data['attachment'] ?? null;
                $file = is_array($file) ? Arr::first($file) : $file;
                $file = $file instanceof TemporaryUploadedFile ? $file : null;
                $user = auth()->user();
                try {
                    app(TicketService::class)->staffReply($record, $user instanceof User ? $user : abort(403), $data['body'] ?? null, $file,
                        (string) ($data['status'] ?? 'answered'), (bool) ($data['sms'] ?? false) && self::canSms($record));
                } catch (ApiException $e) {
                    Notification::make()->danger()->title('پاسخ ارسال نشد')->body($e->getMessage())->send();
                    $action->halt();
                } finally {
                    $file?->delete();
                }
                $record->refresh();
                $hasApp = $record->customer?->pushTokens()->exists() ?? false;
                Notification::make()->success()
                    ->title('پاسخ ارسال شد')
                    ->body($hasApp ? 'اعلانش همین حالا به اپ مشتری فرستاده می‌شود.' : 'مشتری اعلان روشنی ندارد؛ پاسخ را در اپ، در «تیکت‌های پشتیبانی» و زنگوله اعلان‌ها می‌بیند.')
                    ->send();
            });
    }

    public static function details(): Action
    {
        return Action::make('details')
            ->label('وضعیت و دسته')
            ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
            ->color('gray')
            ->modalHeading('وضعیت، اولویت و دسته')
            ->modalSubmitActionLabel('ذخیره')
            ->modalWidth(Width::Medium)
            ->fillForm(fn (Ticket $record): array => $record->only(['status', 'priority', 'category']))
            ->schema([
                Select::make('status')->label('وضعیت')->options(Ticket::STATUSES)->required()->native(false),
                Select::make('priority')->label('اولویت')->options(Ticket::PRIORITIES)->required()->native(false),
                Select::make('category')->label('دسته')->options(Ticket::CATEGORIES)->required()->native(false),
            ])
            ->action(function (Ticket $record, array $data): void {
                $record->forceFill(['priority' => $data['priority'], 'category' => $data['category']])->save();
                if ($data['status'] !== $record->status) {
                    app(TicketService::class)->setStatus($record, $data['status']);
                }
                Notification::make()->success()->title('ذخیره شد')->send();
            });
    }

    public static function assign(): Action
    {
        return Action::make('assign')
            ->label(fn (Ticket $record): string => $record->assigned_to ? 'ارجاع به دیگری' : 'ارجاع')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('gray')
            ->modalHeading('ارجاع تیکت')
            ->modalSubmitActionLabel('ارجاع')
            ->modalWidth(Width::Medium)
            ->fillForm(fn (Ticket $record): array => ['assigned_to' => $record->assigned_to ?? auth()->id()])
            ->schema([
                Select::make('assigned_to')
                    ->label('مسئول پاسخ')
                    ->options(fn (): array => TicketResource::staffOptions())
                    ->placeholder('بدون مسئول')
                    ->searchable()
                    ->native(false),
            ])
            ->action(function (Ticket $record, array $data): void {
                $record->forceFill(['assigned_to' => $data['assigned_to'] ?: null])->save();
                $name = $record->fresh('assignee')->assignee?->name;
                Notification::make()->success()->title($name ? 'به '.$name.' ارجاع شد' : 'ارجاع برداشته شد')->send();
            });
    }

    public static function close(): Action
    {
        return Action::make('close')
            ->label('بستن')
            ->icon(Heroicon::OutlinedLockClosed)
            ->color('gray')
            ->visible(fn (Ticket $record): bool => ! $record->isClosed())
            ->requiresConfirmation()
            ->modalHeading('بستن تیکت')
            ->modalDescription('اگر مشتری دوباره در این تیکت بنویسد، باز می‌شود.')
            ->modalSubmitActionLabel('بستن')
            ->action(function (Ticket $record): void {
                app(TicketService::class)->close($record);
                Notification::make()->success()->title('تیکت بسته شد')->send();
            });
    }

    public static function reopen(): Action
    {
        return Action::make('reopen')
            ->label('بازگشایی')
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('gray')
            ->visible(fn (Ticket $record): bool => $record->isClosed())
            ->action(function (Ticket $record): void {
                app(TicketService::class)->setStatus($record, 'open');
                Notification::make()->success()->title('تیکت دوباره باز شد')->send();
            });
    }

    /** SMS costs money: «مدیریت کل» users only, with the campaign line set up and a mobile number on the account */
    public static function canSms(Ticket $record): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->isSuper()
            && app(BulkSms::class)->configured()
            && Phone::normalize($record->customer?->phone) !== null;
    }

    private static function fa(int $n): string
    {
        return strtr((string) $n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }
}
