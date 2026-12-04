<?php

namespace App\Filament\Resources\FundraiserCampaigns\Pages;

use App\Domain\Engagement\Services\Fundraisers;
use App\Filament\Resources\FundraiserCampaigns\FundraiserCampaignResource;
use App\Filament\Support\FundraiserActions;
use App\Filament\Support\Pages\PeopleListRecords;

/**
 * HROne parity GO-18: the fundraisers register (HR) and the fundraisers open to an employee. "Start a fundraiser" opens
 * directly with ?action=startFundraiser (the Actions launcher links it).
 */
class ListFundraiserCampaigns extends PeopleListRecords
{
    protected static string $resource = FundraiserCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [FundraiserActions::start()];
    }
}
