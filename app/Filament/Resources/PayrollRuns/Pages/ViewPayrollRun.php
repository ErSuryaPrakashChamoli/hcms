<?php

namespace App\Filament\Resources\PayrollRuns\Pages;

use App\Domain\Payroll\Models\PayrollRun;
use App\Filament\Resources\PayrollRuns\PayrollRunResource;
use App\Filament\Resources\PayrollRuns\Widgets\RunCockpit;
use App\Filament\Resources\PayrollRuns\Widgets\RunRecords;
use App\Filament\Support\Pages\PeopleViewRecord;
use App\Filament\Support\PayrollActions;
use Filament\Actions\Action;
use Filament\Schemas\Schema;

/** One payroll run in the look of Run payroll: header and money (RunCockpit), its employees, its details, its records (RunRecords). */
class ViewPayrollRun extends PeopleViewRecord
{
    protected static string $resource = PayrollRunResource::class;

    protected static ?string $title = 'Payroll run';

    /** The next thing to do is the one filled button: Calculate on a draft, then Validate, Approve, Close … */
    protected function getHeaderActions(): array
    {
        return array_map(fn (Action $action) => match ($action->getName()) {
            'calculate' => $action->color(fn (PayrollRun $record) => $record->status === 'draft' ? 'primary' : 'gray'),
            'validate', 'approve', 'finalize', 'publishPayslips', 'markPaid' => $action->color('primary'),
            'paymentDate' => $action->color('gray'),
            default => $action,
        }, PayrollActions::forRun());
    }

    protected function getHeaderWidgets(): array
    {
        return [RunCockpit::class];
    }

    protected function getFooterWidgets(): array
    {
        return [RunRecords::class];
    }

    /** The employees come before the run's details. */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            $this->getRelationManagersContentComponent(),
            $this->getInfolistContentComponent(),
        ]);
    }

    /** The version follows every action of this page, so the widgets show the run as it now is. */
    public function getWidgetData(): array
    {
        $run = PayrollRun::query()->find($this->record->getKey());

        return ['runId' => $this->record->getKey(), 'version' => $run?->status.'|'.$run?->calculated_at?->format('U.u').'|'.$run?->updated_at?->format('U.u')];
    }
}
