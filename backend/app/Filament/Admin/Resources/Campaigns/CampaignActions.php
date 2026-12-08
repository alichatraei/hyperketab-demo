<?php

namespace App\Filament\Admin\Resources\Campaigns;

use App\Filament\Support\Fa;
use App\Models\Campaign;
use App\Models\Customer;
use App\Services\Campaigns\Audience;
use App\Services\Campaigns\Runner;
use App\Services\Sms\BulkSms;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/** «ارسال», «ارسال آزمایشی», «لغو ارسال», «کپی» of a campaign (view page header). */
final class CampaignActions
{
    public static function send(): Action
    {
        return Action::make('send')
            ->label(fn (Campaign $record): string => $record->scheduled_at?->isFuture() ? 'زمان‌بندی ارسال' : 'ارسال')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('primary')
            ->visible(fn (Campaign $record): bool => $record->status === 'draft')
            ->requiresConfirmation()
            ->modalHeading(fn (Campaign $record): string => $record->scheduled_at?->isFuture() ? 'زمان‌بندی ارسال' : 'ارسال پیام')
            ->modalDescription(fn (Campaign $record): string => self::summary($record))
            ->modalSubmitActionLabel(fn (Campaign $record): string => $record->scheduled_at?->isFuture() ? 'زمان‌بندی کن' : 'بفرست')
            ->action(function (Campaign $record, Action $action): void {
                $problem = self::problem($record);
                if ($problem) {
                    Notification::make()->danger()->title('ارسال ممکن نیست')->body($problem)->persistent()->send();
                    $action->halt();
                }
                $later = $record->scheduled_at?->isFuture();
                $record->forceFill(['status' => 'scheduled', 'scheduled_at' => $later ? $record->scheduled_at : now(), 'note' => null])->save();
                Notification::make()->success()
                    ->title($later ? 'برای '.Fa::dateTime($record->scheduled_at).' زمان‌بندی شد' : 'در صف ارسال قرار گرفت')
                    ->body($later ? null : 'ارسال تا یک دقیقه دیگر شروع می‌شود؛ نتیجه در همین صفحه به‌روز می‌شود.')
                    ->send();
            });
    }

    public static function test(): Action
    {
        return Action::make('test')
            ->label('ارسال آزمایشی')
            ->icon(Heroicon::OutlinedBeaker)
            ->color('gray')
            ->visible(fn (Campaign $record): bool => $record->isEditable())
            ->modalHeading('ارسال آزمایشی')
            ->modalDescription('پیام فقط برای همین مشتری و همین حالا فرستاده می‌شود؛ در آمار و صندوق اعلان‌ها حساب نمی‌شود. برای آزمایش اعلان، مشتری باید در نسخه جدید اپ وارد شده و اعلان را روشن کرده باشد.')
            ->modalSubmitActionLabel('بفرست')
            ->schema([
                Select::make('customer_id')
                    ->label('مشتری')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => CampaignResource::customerOptions($search))
                    ->getOptionLabelUsing(fn ($value): string => Audience::customerLabel((int) $value))
                    ->required()
                    ->helperText('نام یا شماره موبایل خودتان را جستجو کنید.'),
                Toggle::make('sms')
                    ->label('پیامک هم بفرست (هزینه دارد)')
                    ->default(false)
                    ->visible(fn (Campaign $record): bool => $record->send_sms),
            ])
            ->action(function (Campaign $record, array $data): void {
                $customer = Customer::query()->findOrFail($data['customer_id']);
                $r = app(Runner::class)->test($record, $customer, (bool) ($data['sms'] ?? false));
                $lines = [];
                if ($record->send_push) {
                    $lines[] = $r['devices'] === 0
                        ? 'این مشتری دستگاهی با اعلان روشن ندارد.'
                        : 'اعلان به '.Fa::number($r['push']).' از '.Fa::number($r['devices']).' دستگاه رسید.';
                }
                if ($r['sms'] !== null) {
                    $lines[] = $r['sms'] ? 'پیامک ارسال شد.' : 'پیامک ارسال نشد.';
                }
                if ($r['error']) {
                    $lines[] = 'خطا: '.$r['error'];
                }
                $ok = ($r['push'] > 0 || ! $record->send_push) && $r['sms'] !== false;
                Notification::make()->{$ok ? 'success' : 'warning'}()->title('ارسال آزمایشی')->body(implode("\n", $lines))->persistent()->send();
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancel')
            ->label(fn (Campaign $record): string => $record->status === 'sending' ? 'توقف ارسال' : 'لغو زمان‌بندی')
            ->icon(Heroicon::OutlinedStopCircle)
            ->color('danger')
            ->visible(fn (Campaign $record): bool => $record->isCancellable())
            ->requiresConfirmation()
            ->modalDescription(fn (Campaign $record): string => $record->status === 'sending'
                ? 'باقی گیرندگان پیام را دریافت نمی‌کنند. آنچه تا الان ارسال شده برنمی‌گردد.'
                : 'پیام ارسال نمی‌شود. بعداً می‌توانید از آن کپی بگیرید و دوباره بفرستید.')
            ->action(function (Campaign $record): void {
                $record->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();
                $record->refreshCounts();
                Notification::make()->success()->title('ارسال لغو شد')->send();
            });
    }

    public static function duplicate(): Action
    {
        return Action::make('duplicate')
            ->label('کپی')
            ->icon(Heroicon::OutlinedDocumentDuplicate)
            ->color('gray')
            ->action(function (Campaign $record, Action $action): void {
                $copy = Campaign::create($record->only(['title', 'body', 'sms_text', 'link_type', 'book_id', 'category_id', 'send_push', 'send_sms', 'segment', 'segment_params'])
                    + ['created_by' => auth()->id()]);
                Notification::make()->success()->title('یک پیش‌نویس از این پیام ساخته شد')->send();
                $action->redirect(CampaignResource::getUrl('edit', ['record' => $copy]));
            });
    }

    /** what will happen, for the confirmation */
    public static function summary(Campaign $c): string
    {
        $s = app(Audience::class)->summary($c->segment, (array) $c->segment_params);
        $lines = ['مخاطبان: '.Audience::describe($c->segment, $c->segment_params).' — '.Fa::number($s['customers']).' مشتری.'];
        if ($c->send_push) {
            $lines[] = 'اعلان روی گوشی '.Fa::number($s['push']).' نفر؛ همه در صندوق اعلان‌های اپ می‌بینند.';
        }
        if ($c->send_sms) {
            $parts = BulkSms::parts((string) $c->sms_text);
            $credit = app(BulkSms::class)->credit();
            $lines[] = 'پیامک به حداکثر '.Fa::number($s['phones']).' شماره × '.Fa::number($parts).' = حدود '.Fa::number($s['phones'] * $parts).' پیامک'
                .($credit !== null ? ' (اعتبار پنل: '.Fa::number($credit).' ریال)' : '').'.';
        }
        $lines[] = $c->scheduled_at?->isFuture() ? 'زمان ارسال: '.Fa::dateTime($c->scheduled_at).'.' : 'ارسال همین حالا شروع می‌شود.';

        return implode(' ', $lines);
    }

    public static function problem(Campaign $c): ?string
    {
        if ($c->send_sms) {
            if ($p = app(BulkSms::class)->problem()) {
                return $p;
            }
            $phones = app(Audience::class)->summary($c->segment, (array) $c->segment_params)['phones'];
            $max = (int) config('hyperketab.campaigns.sms_max');
            if ($phones > $max) {
                return 'این گروه '.Fa::number($phones).' شماره موبایل دارد؛ سقف هر ارسال '.Fa::number($max).' شماره است.';
            }
        }
        if (app(Audience::class)->query($c->segment, (array) $c->segment_params)->doesntExist()) {
            return 'این گروه در حال حاضر هیچ مشتری‌ای ندارد.';
        }

        return null;
    }
}
