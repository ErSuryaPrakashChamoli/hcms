<?php

namespace App\Filament\Resources\EmployeeCodeSeries\Pages;

use App\Domain\Employment\Models\EmployeeCodeSeries;
use App\Domain\Employment\Services\EmployeeCodeGenerator;
use App\Filament\Resources\EmployeeCodeSeries\EmployeeCodeSeriesResource;
use App\Filament\Support\Pages\PeopleManageRecords;
use App\Support\Tenancy\TenantContext;
use Filament\Actions\CreateAction;

class ManageEmployeeCodeSeries extends PeopleManageRecords
{
    protected static string $resource = EmployeeCodeSeriesResource::class;

    public function getSubheading(): ?string
    {
        // The next code belongs to an organisation: a platform operator who has not entered one sees the (empty) list only.
        if (app(TenantContext::class)->id() !== null && ! EmployeeCodeSeries::query()->where('purpose', EmployeeCodeSeries::EMPLOYEE)->exists()) {
            return 'No series is set up yet, so codes continue as '.app(EmployeeCodeGenerator::class)->preview().'.';
        }

        return null;
    }

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New series')];
    }
}
