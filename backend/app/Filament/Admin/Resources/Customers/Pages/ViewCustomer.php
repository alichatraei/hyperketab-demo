<?php

namespace App\Filament\Admin\Resources\Customers\Pages;

use App\Contracts\WalletGateway;
use App\Exceptions\InsufficientBalance;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Customers\CustomerWallet;
use App\Filament\Support\Fa;
use App\Models\Customer;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Throwable;

/** Customer profile + TeraWallet balance/transactions, with «افزایش موجودی» / «کسر از موجودی». */
class ViewCustomer extends ViewRecord
{
    protected static string $resource = CustomerResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->walletAction('credit'),
            $this->walletAction('debit'),
        ];
    }

    protected function walletAction(string $type): Action
    {
        $credit = $type === 'credit';

        return Action::make($type)
            ->label($credit ? 'افزایش موجودی' : 'کسر از موجودی')
            ->icon($credit ? Heroicon::OutlinedPlusCircle : Heroicon::OutlinedMinusCircle)
            ->color($credit ? 'success' : 'danger')
            ->modalHeading($credit ? 'افزایش موجودی کیف پول' : 'کسر از موجودی کیف پول')
            ->modalDescription(function (Customer $record): string {
                $wallet = CustomerWallet::for($record);

                return $wallet->ok ? 'موجودی فعلی: '.Fa::toman($wallet->balance) : (string) $wallet->error;
            })
            ->modalSubmitActionLabel($credit ? 'افزایش موجودی' : 'کسر از موجودی')
            ->schema([
                TextInput::make('amount')
                    ->label('مبلغ')
                    ->suffix('تومان')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(1_000_000_000)
                    ->required(),
                Textarea::make('note')
                    ->label('توضیح (در تاریخچه کیف پول مشتری دیده می‌شود)')
                    ->default($credit ? 'افزایش موجودی توسط پشتیبانی هایپر کتاب' : 'کسر از موجودی توسط پشتیبانی هایپر کتاب')
                    ->required()
                    ->maxLength(255)
                    ->rows(2),
            ])
            ->action(function (array $data, Customer $record, Action $action) use ($credit, $type): void {
                $amount = (int) $data['amount'];
                $wallet = app(WalletGateway::class);

                try {
                    $transactionId = $credit
                        ? $wallet->credit((int) $record->wp_user_id, $amount, $data['note'])
                        : $wallet->debit((int) $record->wp_user_id, $amount, $data['note']);
                } catch (InsufficientBalance $e) {
                    Notification::make()
                        ->danger()
                        ->title('موجودی کافی نیست')
                        ->body('موجودی فعلی '.Fa::toman($e->balance).' است.')
                        ->send();
                    $action->halt();

                    return;
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()
                        ->danger()
                        ->title('ارتباط با کیف پول سایت برقرار نشد')
                        ->body('تغییری در موجودی ایجاد نشد؛ کمی بعد دوباره تلاش کنید.')
                        ->send();
                    $action->halt();

                    return;
                }

                logger()->info('panel.wallet.'.$type, [
                    'admin_id' => auth()->id(),
                    'customer_id' => $record->getKey(),
                    'wp_user_id' => $record->wp_user_id,
                    'amount' => $amount,
                    'transaction' => $transactionId,
                ]);
                CustomerWallet::forget($record);

                Notification::make()
                    ->success()
                    ->title(($credit ? 'موجودی افزایش یافت: ' : 'از موجودی کسر شد: ').Fa::toman($amount))
                    ->body('شناسه تراکنش: '.$transactionId)
                    ->send();
            });
    }
}
