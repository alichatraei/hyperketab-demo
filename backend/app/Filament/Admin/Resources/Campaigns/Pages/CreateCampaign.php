<?php

namespace App\Filament\Admin\Resources\Campaigns\Pages;

use App\Filament\Admin\Resources\Campaigns\CampaignResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

/** A new campaign is saved as a draft; it is sent from its page («ارسال آزمایشی», then «ارسال»). */
class CreateCampaign extends CreateRecord
{
    protected static string $resource = CampaignResource::class;

    protected static ?string $title = 'پیام گروهی جدید';

    protected static bool $canCreateAnother = false;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['created_by'] = auth()->id();

        return $data;
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('ذخیره پیش‌نویس');
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'پیش‌نویس ذخیره شد؛ از همین صفحه آزمایش کنید و بفرستید';
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
