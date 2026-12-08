<?php

namespace App\Filament\Admin\Resources\Campaigns\Pages;

use App\Filament\Admin\Resources\Campaigns\CampaignActions;
use App\Filament\Admin\Resources\Campaigns\CampaignResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewCampaign extends ViewRecord
{
    protected static string $resource = CampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CampaignActions::send(),
            CampaignActions::test(),
            EditAction::make(),
            CampaignActions::cancel(),
            CampaignActions::duplicate(),
        ];
    }
}
