<?php

namespace App\Filament\Support\Compensation;

use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compensation\Models\CompensationChange;
use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Services\SalaryAssignments;
use App\Domain\Compensation\Services\SalaryRevisions;
use App\Domain\Compensation\Services\StructureMatches;
use App\Domain\Compensation\Support\CompensationSnapshot;
use App\Domain\Compensation\Support\StructureMatch;
use App\Domain\Compliance\Support\StateLevies;
use App\Domain\Compliance\Support\StatutoryContext;
use App\Domain\Employment\Actions\ChangeStatutoryApplicabilityAction;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\RecruitmentOfferedPay;
use App\Domain\Employment\Services\SensitiveAccessAuditor;
use App\Domain\Enterprise\Services\CurrencyRates;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Letters\Services\Letters;
use App\Domain\Payroll\Contracts\SalaryArrearsWriter;
use App\Domain\Payroll\Services\SalaryProposalPreview;
use App\Domain\Payroll\Support\RegularTakeHome;
use App\Filament\Resources\CompensationChanges\CompensationChangeResource;
use App\Filament\Resources\EmployeePaymentModes\EmployeePaymentModeResource;
use App\Filament\Support\Review\Outcome;
use App\Support\Money\IndianNumber;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\View;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * One employee's salary change as a four-step wizard (owner, 2026-11-27), shared by Employee 360 → Current salary and the
 * salary structures register: Employee statutory (PF, ESI, PT, tax regime; changed through the Employee 360 action) →
 * Salary details → Compare (every component before → after with its percentage, the deductions, net pay, employer
 * contributions and CTC, the statutory estimate and the salary checks) → Review.
 *
 * Three purposes: "Assign salary" (the first salary), "Revise salary" (a new salary from a date: a hike % or a new amount
 * on CTC, gross pay or net pay — SalaryRevisions works gross and net out through the structure's formulas) and "Edit salary
 * in force" (a correction on the same date that replaces the salary in force). Every one only PROPOSES through
 * SalaryAssignments → CompensationChanges: a reviewer, an approver and an executor (other people) decide it, and the
 * audit trail keeps each step.
 */
final class SalaryChangeWizard
{
    public const PURPOSES = ['assign' => 'Assign salary', 'revise' => 'Revise salary', 'correct' => 'Edit salary in force'];

    /** Keys of the form the services and the review read. */
    public const FORM_KEYS = ['change_type', 'effective_from', 'salary_structure_id', 'basis', 'ctc_mode', 'ctc_annual', 'target_monthly', 'increase_percent', 'currency',
        'variable_target_annual', 'component_values', 'reason', 'internal_notes', 'submit', 'change_statutory'];

    /** Assign for an employee who never had a salary, else revise. */
    public static function purposeFor(Employee $employee): string
    {
        return app(CompensationOutput::class)->history($employee)->isEmpty() ? 'assign' : 'revise';
    }

    /** The salary an edit corrects, or a revision starts from: the one in force today, else the latest approved one. */
    public static function base(Employee $employee): ?CompensationSnapshot
    {
        $output = app(CompensationOutput::class);

        return $output->on($employee, today()) ?? $output->history($employee)->last();
    }

    /** Seeing the statutory details is a sensitive read, audited as on Employee 360. */
    public static function auditOpening(Employee $employee, string $purpose): void
    {
        if (auth()->user()?->can('viewSensitive', $employee)) {
            app(SensitiveAccessAuditor::class)->recordView($employee, 'statutory', $purpose === 'assign' ? 'assign_salary' : $purpose.'_salary');
        }
    }

    /** @return list<Step> */
    public static function steps(Employee $record, string $purpose, ?string $from = null): array
    {
        $current = $purpose === 'assign' ? null : self::base($record);
        $label = fn (string $purpose) => match ($purpose) {
            'assign' => 'Structure, amount and the date', 'correct' => 'The salary in force, corrected', default => 'Hike % or new amount, on CTC, gross or net',
        };

        return [
            Step::make('Employee statutory')->schema(self::statutorySchema($record)),
            Step::make('Salary details')->description($label($purpose))->schema(self::fields($record, $current, $purpose, $from)),
            Step::make($purpose === 'assign' ? 'Breakup' : 'Compare')->schema([
                View::make('filament.compensation.salary-change-preview')->columnSpanFull()
                    ->viewData(fn (Get $get) => self::previewData($record, self::formState($get), $purpose)),
                Actions::make([
                    Action::make('printBreakup')->label('Print breakup')->icon(Heroicon::OutlinedPrinter)->color('gray')
                        ->action(fn (Get $get) => self::printProposal((int) $record->id, self::formState($get), $purpose)),
                ]),
            ]),
            Step::make('Review')->schema([
                Text::make(fn (Get $get) => self::reviewOutcome($record, self::formState($get), $purpose)),
            ]),
        ];
    }

    /**
     * Step 2. "Revise on" CTC (a year), gross pay or net pay (a month); "How" a hike %, a new amount or (a structure change
     * only) the salary in force kept. An edit keeps the date of the salary in force and is a correction. `$from`: the first
     * day of the pay month the salary is wanted for. A first salary starts from the pay agreed in recruitment, when the
     * employee came from there (owner, 2026-12-28).
     *
     * @return list<mixed>
     */
    public static function fields(Employee $record, ?CompensationSnapshot $current, string $purpose, ?string $from = null): array
    {
        $correct = $purpose === 'correct';
        $currencies = (array) config('humiq.compensation.currencies', []);
        $base = app(CurrencyRates::class)->baseCurrency();
        $modes = match (true) {
            $current === null => ['amount' => 'Amount'],
            $correct => ['amount' => 'New amount', 'percent' => 'Change by %'],
            default => ['percent' => 'Hike %', 'amount' => 'New amount', 'keep' => 'Keep the salary in force (structure change only)'],
        };
        $basis = fn (Get $get): string => array_key_exists((string) $get('basis'), SalaryRevisions::BASES) ? (string) $get('basis') : 'ctc';
        $word = fn (Get $get): string => $basis($get) === 'ctc' ? 'CTC' : mb_strtolower(SalaryRevisions::BASES[$basis($get)]);
        $offers = app(RecruitmentOfferedPay::class);
        $offered = $purpose === 'assign' ? $offers->handOver($record) : null;

        return [
            ...($offered !== null ? [Text::make('Filled in from the pay agreed in '.($offered->system?->name ?? 'recruitment').'. '.$offers->note($offered))] : []),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                Select::make('change_type')->label('Change type')->options((array) config('humiq.compensation.change_types'))->required()
                    ->default(match ($purpose) {
                        'assign' => 'hire', 'correct' => 'correction', default => 'revision'
                    })
                    ->disabled($correct)->dehydrated(),
                DatePicker::make('effective_from')->label($correct ? 'Salary in force since' : 'Salary effective from')->native(false)->required()
                    ->default(self::defaultDate($record, $current, $purpose, $from))
                    ->disabled($correct)->dehydrated()->live()
                    ->helperText($correct ? 'Replaces the salary in force from its own date.' : null),
                Select::make('salary_structure_id')->label('Salary structure (pay group)')->required()->live()
                    ->options(fn (Get $get) => self::structureOptions($record, $current, $get('effective_from') ?? self::defaultDate($record, $current, $purpose, $from)))
                    ->default($current !== null ? 'keep' : ($offered !== null ? $offers->structureId($offered) : null) ?? app(StructureMatches::class)->best($record, self::defaultDate($record, $current, $purpose, $from))?->structure->id),
                Radio::make('basis')->label($purpose === 'revise' ? 'Revise on' : 'Give the salary as')->options(SalaryRevisions::BASES)->default('ctc')->required()->inline()->live()
                    ->helperText('CTC is for a year, gross and take-home for a month before income tax.'),
                Radio::make('ctc_mode')->label('How')->options($modes)->required()->live()->inline()
                    ->default($purpose === 'revise' ? 'percent' : 'amount'),
                // Owner, 2026-11-28: the hike is decided while looking at the salary it changes, so every figure that moves it
                // refreshes the "now → new" panel under it as it is typed.
                TextInput::make('increase_percent')->label(fn (Get $get) => ($correct ? 'Change in ' : 'Hike on ').$word($get).' (%)')
                    ->numeric()->minValue(-99.99)->maxValue(1000)->suffix('%')->live(debounce: 500)
                    ->visible(fn (Get $get) => $get('ctc_mode') === 'percent')->required(fn (Get $get) => $get('ctc_mode') === 'percent'),
                TextInput::make('ctc_annual')->label('Annual CTC')->numeric()->minValue(1)->maxValue(999999999999)->live(debounce: 600)
                    ->visible(fn (Get $get) => $get('ctc_mode') === 'amount' && $basis($get) === 'ctc')
                    ->helperText('Worked out for structures built from component amounts.')
                    ->default($current?->ctcAnnual ?? $offered?->offered_ctc),
                TextInput::make('target_monthly')->label(fn (Get $get) => 'New '.$word($get).($basis($get) === 'net' ? '' : ' (a month)'))->numeric()->minValue(1)->maxValue(99999999999)->live(debounce: 600)
                    ->visible(fn (Get $get) => $get('ctc_mode') === 'amount' && $basis($get) !== 'ctc')
                    ->required(fn (Get $get) => $get('ctc_mode') === 'amount' && $basis($get) !== 'ctc'),
                Select::make('currency')->options(array_combine($currencies, $currencies) ?: [])->required(fn (Get $get) => $get('ctc_mode') === 'amount')
                    ->visible(fn (Get $get) => $get('ctc_mode') === 'amount')->default($current?->currency ?? (in_array($offered?->offer_currency, $currencies, true) ? $offered->offer_currency : $base))->live(),
                View::make('filament.compensation.salary-change-impact')->columnSpanFull()
                    ->visible(fn (Get $get) => filled($get('ctc_mode')))
                    ->viewData(fn (Get $get) => self::impact($record, self::formState($get), $purpose)),
                TextInput::make('variable_target_annual')->label('Variable pay target (a year)')->numeric()->minValue(0)->default($current?->variableTargetAnnual ?? ((float) $offered?->offered_variable_pay > 0 ? $offered->offered_variable_pay : null)),
            ]),
            Section::make('Fixed amounts and inputs')
                ->collapsible()->collapsed()->schema([
                    KeyValue::make('component_values')->hiddenLabel()->keyLabel('Component code')->valueLabel('Amount (a month)')
                        ->default($current?->componentValues ?? []),
                ]),
            Textarea::make('reason')->label('Reason (shown with the change)')->default($offered !== null ? $offers->reason($offered) : null)->required()->maxLength(2000),
            Textarea::make('internal_notes')->label('Internal notes (never shown to the employee)')->maxLength(2000),
            Toggle::make('submit')->label('Submit for review now')->default(true)
                ->helperText('Other people review, approve and execute it.'),
        ];
    }

    /** A first salary from the joining date (this month at the earliest); a revision from the first of next month; an edit from its own date. */
    /**
     * Owner, 2026-12-10: the structures that apply to the employee on the date first, the most specific first, each saying
     * why ("named for this employee", "for their department", …); every other active structure after them.
     *
     * @return array<int|string, string>
     */
    public static function structureOptions(Employee $record, ?CompensationSnapshot $current, mixed $on): array
    {
        try {
            $day = Carbon::parse((string) $on)->toDateString();
        } catch (Throwable) {
            $day = today()->toDateString();
        }
        $applies = collect(app(StructureMatches::class)->for($record, $day))
            ->mapWithKeys(fn (StructureMatch $match) => [$match->structure->id => $match->structure->name.' — '.lcfirst($match->reason)])->all();

        return ($current !== null ? ['keep' => 'Keep the structure in force ('.$current->structureCode.')'] : [])
            + $applies
            + SalaryStructure::query()->where('status', 'active')->whereKeyNot(array_keys($applies))->orderBy('name')->pluck('name', 'id')->all();
    }

    private static function defaultDate(Employee $record, ?CompensationSnapshot $current, string $purpose, ?string $from = null): string
    {
        // Opened from a pay month (Run payroll): the salary starts with that month, or on joining inside it.
        if ($from !== null && $purpose !== 'correct') {
            return $record->joining_date !== null ? $record->joining_date->copy()->max(Carbon::parse($from))->toDateString() : $from;
        }

        return match ($purpose) {
            'correct' => ($current?->effectiveFrom ?? today())->toDateString(),
            'assign' => ($joins = $record->joining_date ?? app(RecruitmentOfferedPay::class)->handOver($record)?->expected_joining_date) !== null
                ? $joins->copy()->max(today()->startOfMonth())->toDateString() : today()->toDateString(),
            default => now()->startOfMonth()->addMonth()->toDateString(),
        };
    }

    /**
     * Step 1: the statutory details as Employee 360 shows them, changed through its action. Owner, 2026-11-28: the
     * employee's state is chosen from the list (it decides professional tax and LWF alike; each state says what it
     * levies, and a state without PT or LWF shows them as not applicable); LWF is on the employee as PF and PT are; ESI
     * cannot be switched on while the employee's wages under the Labour Codes are above the ESI ceiling (checked here on
     * the salary in force, and again on the proposed salary when it is proposed).
     *
     * @return list<mixed>
     */
    public static function statutorySchema(Employee $record): array
    {
        $user = auth()->user();
        if (! $user->can('viewSensitive', $record)) {
            return [Text::make(('Statutory details need '.PermissionName::phrase('employee.sensitive.view').'.'))];
        }
        $detail = $record->statutoryDetail()->first();
        $html = '<dl class="grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-2" data-statutory-summary>'
            .collect(self::statutoryFacts($record))->map(fn ($v, $k) => '<div class="flex justify-between gap-3"><dt class="text-gray-500 dark:text-gray-400">'.e($k).'</dt><dd class="text-end">'.e($v).'</dd></div>')->implode('')
            .'</dl>'.($detail === null ? '<p class="mt-2 text-sm text-warning-600">No statutory details on file: payroll applies PF, PT and LWF by default (PT and LWF where the state has them).</p>' : '');
        $schema = [Text::make(new HtmlString($html))];
        if (! $user->can('updateSensitive', $record)) {
            return [...$schema, Text::make(('Changing statutory details needs '.PermissionName::phrase('employee.sensitive.update').'.'))];
        }
        $levies = app(StateLevies::class);
        $context = self::statutoryContext($record);
        $esi = self::esiInForce($record);
        $esiBlocked = $esi !== null && ! $esi['eligible'];
        $stateName = fn (Get $get): string => $levies->name($get('pt_state_code')) ?? (string) $get('pt_state_code');

        return [...$schema,
            Toggle::make('change_statutory')->label('Change statutory details')->default(false)->live(),
            Grid::make(['default' => 1, 'md' => 2])->visible(fn (Get $get) => (bool) $get('change_statutory'))->schema([
                Select::make('pt_state_code')->label('State (decides professional tax and LWF)')->searchable()->live()
                    // A code recorded earlier that is not in the list stays selectable.
                    ->options(fn (mixed $state) => $levies->options() + (filled($state) && is_string($state) && ! array_key_exists($state, (array) config('humiq.compliance.states')) ? [$state => $state] : []))
                    ->default($detail?->pt_state_code ?: $context?->ptState)
                    ->helperText(fn (Get $get) => self::stateHelp($get('pt_state_code'), $context))
                    ->columnSpanFull(),
                Toggle::make('pf_applicable')->label('PF applicable')->default($detail?->pf_applicable ?? true),
                Toggle::make('esic_applicable')->label('ESI applicable')
                    ->default($esiBlocked ? false : (bool) ($detail?->esic_applicable ?? false))
                    ->disabled($esiBlocked)->dehydrated()
                    ->helperText(self::esiHelp($esi)),
                Toggle::make('pt_applicable')->label('PT applicable')->default($detail?->pt_applicable ?? true)
                    ->visible(fn (Get $get) => $levies->pt($get('pt_state_code')) !== false),
                Text::make(fn (Get $get) => new HtmlString('<span class="text-sm">'.e($stateName($get)).' has no professional tax on salaries.</span>'))
                    ->visible(fn (Get $get) => $levies->pt($get('pt_state_code')) === false),
                Toggle::make('lwf_applicable')->label('LWF applicable')->default($detail?->lwf_applicable ?? true)
                    ->helperText('Off for supervisors and managers the state Act leaves out.')
                    ->visible(fn (Get $get) => $levies->lwf($get('pt_state_code')) !== false),
                Text::make(fn (Get $get) => new HtmlString('<span class="text-sm">'.e($stateName($get)).' has no labour welfare fund contribution.</span>'))
                    ->visible(fn (Get $get) => $levies->lwf($get('pt_state_code')) === false),
                Toggle::make('gratuity_applicable')->label('Gratuity applicable')->default($detail?->gratuity_applicable ?? true)
                    ->helperText('Off for consultants who are not employees.'),
                Select::make('tax_regime')->label('Tax regime')->options(['old' => 'Old regime', 'new' => 'New regime'])->default($detail?->tax_regime),
                Textarea::make('statutory_reason')->label('Reason for change')->required(fn (Get $get) => (bool) $get('change_statutory'))->maxLength(1000)->columnSpanFull(),
            ]),
        ];
    }

    /** Where payroll finds the employee's statutory obligations today (null when it cannot be worked out). */
    private static function statutoryContext(Employee $record): ?StatutoryContext
    {
        try {
            return app(SalaryProposalPreview::class)->contextOn($record, today());
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** The ESI test on the salary in force today (null: no salary in force, or its breakup cannot be worked out). */
    private static function esiInForce(Employee $record): ?array
    {
        try {
            $segment = app(SalaryRevisions::class)->inForce($record, today());

            return $segment !== null ? app(SalaryProposalPreview::class)->esiEligibility($record, $segment) : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** @param  array{wages: float, ceiling: ?float, eligible: bool, code: bool}|null  $esi */
    private static function esiHelp(?array $esi): string
    {
        $money = fn (?float $v) => SalaryFormat::money($v, 'INR');
        if ($esi === null || $esi['ceiling'] === null) {
            return 'Checked against the ESI ceiling when proposed.';
        }
        $wages = $esi['code'] ? 'wages under the Labour Codes' : 'ESI wages';

        return $esi['eligible']
            ? 'The salary in force gives '.$wages.' of '.$money($esi['wages']).' a month, within the '.$money($esi['ceiling']).' ESI ceiling.'
            : 'Cannot be switched on: the salary in force gives '.$wages.' of '.$money($esi['wages']).' a month, above the '.$money($esi['ceiling']).' ESI ceiling.';
    }

    /** What the chosen state levies, and when the establishment's state overrides it. */
    private static function stateHelp(?string $state, ?StatutoryContext $context): string
    {
        $levies = app(StateLevies::class);
        $out = [];
        if (filled($state)) {
            $pt = $levies->pt($state);
            $lwf = $levies->lwf($state);
            $name = $levies->name($state) ?? $state;
            $out[] = match (true) {
                $pt === null && $lwf === null => $name.': not a state HumIQ has statutory rules for.',
                $pt && $lwf => $name.' levies professional tax and has a labour welfare fund.',
                (bool) $pt => $name.' levies professional tax; it has no labour welfare fund.',
                (bool) $lwf => $name.' has a labour welfare fund; it levies no professional tax.',
                default => $name.' has neither professional tax nor a labour welfare fund.',
            };
        } else {
            $out[] = 'Professional tax and LWF need the work state.';
        }
        if ($context !== null && $context->ptStateSource === 'establishment' && $context->establishmentSource === 'assignment' && filled($context->ptState)) {
            $out[] = 'While the employee is assigned to '.($context->establishment?->name ?? 'an establishment').', payroll uses its state ('.($levies->name($context->ptState) ?? $context->ptState).').';
        }

        return implode(' ', $out);
    }

    /**
     * The statutory details payroll applies, numbers never shown (only whether they are on file).
     *
     * @return array<string, string>
     */
    public static function statutoryFacts(Employee $record): array
    {
        $detail = $record->statutoryDetail()->first();
        $yes = fn (?bool $value) => $value === null ? '—' : ($value ? 'Yes' : 'No');
        $onFile = fn (?string $value) => filled($value) ? 'On file' : 'Missing';
        $state = self::stateSummary($record);

        return [
            'PF applicable' => $detail === null ? 'Yes (default)' : $yes($detail->pf_applicable), 'ESI applicable' => $yes($detail?->esic_applicable),
            'PT applicable' => $detail === null ? 'Yes (default)' : $yes($detail->pt_applicable),
            'LWF applicable' => ($detail?->lwf_applicable ?? null) === null ? 'Yes (default)' : $yes($detail->lwf_applicable),
            'Gratuity applicable' => ($detail?->gratuity_applicable ?? null) === null ? 'Yes (default)' : $yes($detail->gratuity_applicable),
            'State (PT and LWF)' => $state['label'] ?? '—', 'Tax regime (statutory details)' => $detail?->tax_regime ? ucfirst((string) $detail->tax_regime) : '—',
            'PAN' => $onFile($detail?->pan), 'UAN' => $onFile($detail?->uan), 'ESI number' => $onFile($detail?->esic_number),
        ];
    }

    /**
     * The state payroll uses for PT and LWF today, what it levies and where it comes from.
     *
     * @return array{code: ?string, label: ?string, levies: ?string, source: ?string}
     */
    public static function stateSummary(Employee $record): array
    {
        $context = self::statutoryContext($record);
        $code = $context?->ptState ?: $record->statutoryDetail()->value('pt_state_code');
        if (blank($code)) {
            return ['code' => null, 'label' => null, 'levies' => null, 'source' => null];
        }
        $levies = app(StateLevies::class);
        $pt = $levies->pt($code);
        $lwf = $levies->lwf($code);
        $what = match (true) {
            $pt === null && $lwf === null => null,
            $pt && $lwf => 'PT and LWF',
            (bool) $pt => 'PT, no LWF',
            (bool) $lwf => 'LWF, no PT',
            default => 'no PT, no LWF',
        };
        $source = match ($context?->ptStateSource) {
            'establishment' => 'from the establishment', 'employee_override' => 'chosen on the employee', 'legacy_company_profile' => 'from the company statutory profile', default => null,
        };

        return ['code' => $code, 'label' => ($levies->name($code) ?? $code).($what ? ' — '.$what : ''), 'levies' => $what, 'source' => $source];
    }

    /**
     * The statutory details as states for the Current salary card: whether PF, ESI, PT and LWF apply (yes / no / not set,
     * and whether that is payroll's default), the state for PT and LWF with what it levies, the tax regime, whether the
     * company keeps gratuity inside CTC, and which numbers are on file (never the numbers).
     *
     * @return array{applies: array<string, array{state: string, default: bool}>, pt_state: ?string, state_source: ?string, regime: ?string, gratuity: string, ids: array<string, bool>, recorded: bool}
     */
    public static function statutoryDetails(Employee $record): array
    {
        $detail = $record->statutoryDetail()->first();
        $state = fn (?bool $value) => $value === null ? 'unset' : ($value ? 'yes' : 'no');
        $summary = self::stateSummary($record);
        $context = self::statutoryContext($record);
        $levies = app(StateLevies::class);
        // PT and LWF in a state without them are "not applicable", whatever the employee's switch says.
        $levied = fn (string $levy) => $summary['code'] === null ? null : ($levy === 'PT' ? $levies->pt($summary['code']) : $levies->lwf($summary['code']));
        $lwf = $detail?->lwf_applicable ?? null;

        return [
            'applies' => [
                'PF' => ['state' => $detail === null ? 'yes' : $state($detail->pf_applicable), 'default' => $detail === null],
                'ESI' => ['state' => $state($detail?->esic_applicable), 'default' => false],
                'PT' => $levied('PT') === false ? ['state' => 'na', 'default' => false] : ['state' => $detail === null ? 'yes' : $state($detail->pt_applicable), 'default' => $detail === null],
                'LWF' => $levied('LWF') === false ? ['state' => 'na', 'default' => false] : ['state' => $lwf === null ? 'yes' : $state($lwf), 'default' => $lwf === null],
            ],
            'pt_state' => $summary['label'],
            'state_source' => $summary['source'],
            'regime' => $detail?->tax_regime ? ucfirst((string) $detail->tax_regime).' regime' : null,
            'gratuity' => match (true) {
                ! ($detail?->gratuity_applicable ?? true) => 'Does not apply',
                (bool) ($context?->legacy->getAttributes()['gratuity_in_ctc'] ?? false) => 'Part of CTC',
                default => 'Over and above CTC',
            },
            'ids' => ['PAN' => filled($detail?->pan), 'UAN' => filled($detail?->uan), 'ESI number' => filled($detail?->esic_number)],
            'recorded' => $detail !== null,
        ];
    }

    /** @return array<string, mixed> the form's values the services read, plus the statutory toggle */
    public static function formState(Get $get): array
    {
        $state = [];
        foreach (self::FORM_KEYS as $key) {
            $state[$key] = $get($key);
        }
        $state['component_values'] = self::keyValues($state['component_values']);

        return $state;
    }

    /**
     * A key-value field's amounts by component code. While the form is open the field holds rows ({key, value}); its saved
     * state is code => amount. Either way the services get code => amount.
     *
     * @return array<string, mixed>
     */
    public static function keyValues(mixed $state): array
    {
        $out = [];
        foreach ((array) $state as $key => $row) {
            if (is_array($row) && array_key_exists('key', $row)) {
                if (filled($row['key'])) {
                    $out[trim((string) $row['key'])] = $row['value'] ?? null;
                }
            } elseif (! is_array($row)) {
                $out[(string) $key] = $row;
            }
        }

        return $out;
    }

    /**
     * The compare step: the proposal worked out (a gross or net target solved), the breakup for this employee, before →
     * after with every line's change, the read-only statutory estimate, the salary checks and the payment mode — or why
     * the proposal would be refused.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function previewData(Employee $employee, array $state, string $purpose = 'assign'): array
    {
        $user = auth()->user();
        $assignments = app(SalaryAssignments::class);
        $revisions = app(SalaryRevisions::class);
        $state = self::forPurpose($employee, $state, $purpose);
        try {
            if (($refusal = $assignments->refusal($employee, $user)) !== null) {
                throw new RuntimeException($refusal);
            }
            $resolved = $revisions->resolve($employee, $state);
            $proposal = $assignments->check($employee, $resolved['input'], $user);
            $segment = $assignments->segment($employee, $proposal) ?? throw new RuntimeException('The structure has no approved version on the effective date.');
            $result = app(SalaryProposalPreview::class)->for($employee, $segment);
            $current = app(CompensationOutput::class)->on($employee, $proposal['effective_from']);
            $before = $current !== null ? $revisions->segmentFor($employee, $current, $proposal['effective_from']) : null;
            $compare = $revisions->compare($employee, $before, $segment, $result);
        } catch (RuntimeException $e) {
            return ['failure' => 'This proposal would be refused: '.$e->getMessage(), 'result' => null, 'proposal' => null, 'current' => null, 'compare' => null, 'solved' => null, 'payModesUrl' => null, 'purpose' => $purpose];
        } catch (Throwable $e) {
            report($e);

            return ['failure' => 'The preview could not be worked out from these values.', 'result' => null, 'proposal' => null, 'current' => null, 'compare' => null, 'solved' => null, 'payModesUrl' => null, 'purpose' => $purpose];
        }

        return [
            'failure' => null, 'result' => $result, 'proposal' => $proposal, 'current' => $current, 'compare' => $compare, 'solved' => $resolved['solved'], 'purpose' => $purpose,
            'payModesUrl' => EmployeePaymentModeResource::canViewAny() ? EmployeePaymentModeResource::getUrl('index', ['tableSearch' => $employee->employee_code]) : null,
            'arrears' => self::arrears($employee, $proposal, $compare),
        ];
    }

    /**
     * Owner, 2026-11-28: "the comparison is to decide the hike wisely — it must be on the same page". Under the hike (or
     * the new amount) on Salary details: CTC a year, gross and net pay a month, as in force on the effective date → with
     * this change, the change and its percentage; the row the change is given on stands out. Before a hike or an amount
     * is entered, the salary in force alone. The Compare step keeps the line-by-line breakup.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function impact(Employee $employee, array $state, string $purpose = 'assign'): array
    {
        $state = self::forPurpose($employee, $state, $purpose);
        $basis = array_key_exists((string) ($state['basis'] ?? ''), SalaryRevisions::BASES) ? (string) $state['basis'] : 'ctc';
        $mode = (string) ($state['ctc_mode'] ?? '');
        $given = match ($mode) {
            'percent' => is_numeric($state['increase_percent'] ?? null),
            'amount' => is_numeric($basis === 'ctc' ? ($state['ctc_annual'] ?? null) : ($state['target_monthly'] ?? null)),
            'keep' => true,
            default => false,
        };
        // The figures only: the reason is typed below the hike, so it is not asked for yet (Next still requires it).
        $preview = $given ? self::previewData($employee, ['reason' => filled($state['reason'] ?? null) ? $state['reason'] : 'Working out the figures'] + $state, $purpose) : null;
        $headline = $preview['compare']['headline'] ?? null;
        $currency = (string) ($preview['compare']['currency'] ?? '');

        // The salary in force on the effective date, worked out on its own when there is no proposal to compare yet.
        $before = null;
        if ($headline !== null) {
            $before = $headline['gross_before'] !== null ? ['ctc' => $headline['ctc_before'], 'gross' => $headline['gross_before'], 'net' => $headline['net_before']] : null;
        } elseif ($purpose !== 'assign') {
            try {
                $date = Carbon::parse($state['effective_from'] ?? today())->startOfDay();
                $revisions = app(SalaryRevisions::class);
                $snapshot = app(CompensationOutput::class)->on($employee, $date);
                $segment = $snapshot !== null ? $revisions->segmentFor($employee, $snapshot, $date) : null;
                if ($segment !== null) {
                    $alone = $revisions->compare($employee, null, $segment);
                    $before = ['ctc' => $alone['headline']['ctc_annual'], 'gross' => $alone['headline']['gross_monthly'], 'net' => $alone['headline']['net_monthly']];
                    $currency = $alone['currency'];
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        $after = $headline !== null ? ['ctc' => $headline['ctc_annual'], 'gross' => $headline['gross_monthly'], 'net' => $headline['net_monthly']] : null;

        $rows = [];
        foreach (['ctc' => 'Annual CTC', 'gross' => 'Gross pay a month', 'net' => RegularTakeHome::LABEL] as $key => $label) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;
            $rows[] = [
                'key' => $key, 'label' => $label, 'before' => $old, 'after' => $new, 'given' => $key === $basis && $mode !== 'keep',
                'change' => $old !== null && $new !== null ? round($new - $old, 2) : null,
                'percent' => $old !== null && $new !== null && abs($old) >= 0.005 ? round(($new - $old) / $old * 100, 2) : null,
            ];
        }
        $word = $basis === 'ctc' ? 'CTC' : mb_strtolower(SalaryRevisions::BASES[$basis]);

        return [
            'purpose' => $purpose, 'basis' => $basis, 'mode' => $mode, 'given' => $given, 'currency' => $currency ?: null, 'rows' => $rows,
            'hasBefore' => $before !== null, 'hasAfter' => $after !== null, 'complete' => (bool) ($preview['compare']['complete'] ?? true),
            'failure' => $preview['failure'] ?? null, 'solved' => $preview['solved'] ?? null, 'arrears' => $preview['arrears'] ?? null,
            'effective' => filled($state['effective_from'] ?? null) ? Carbon::parse($state['effective_from'])->format('j M Y') : null,
            'hint' => '',
        ];
    }

    /**
     * Owner, 2026-11-27: a date in a month whose payroll is finalised. Which closed months the change reaches, the month
     * that pays their difference, and a rough figure (the change in gross pay a month × the months reached, from the
     * date) — the exact arrears are worked out per pay item, on each month's attendance, when the change takes effect.
     * Null when no closed month is reached.
     *
     * @param  array<string, mixed>  $proposal
     * @param  array<string, mixed>|null  $compare
     * @return array<string, mixed>|null
     */
    public static function arrears(Employee $employee, array $proposal, ?array $compare): ?array
    {
        $writer = app(SalaryArrearsWriter::class);
        $from = Carbon::parse($proposal['effective_from'])->startOfDay();
        $reach = $writer->reach((int) $employee->id, $from);
        if ($reach === null) {
            return null;
        }
        $months = 0.0;
        foreach ($reach['months'] as $month) {
            [$start, $end] = [Carbon::parse($month['start']), Carbon::parse($month['end'])];
            $months += ($start->max($from)->diffInDays($end) + 1) / ($start->diffInDays($end) + 1);
        }
        $monthly = (float) ($compare['headline']['gross_change'] ?? 0.0);

        return $reach + [
            'enabled' => $writer->enabled(), 'first' => $reach['months'][0]['label'], 'last' => end($reach['months'])['label'], 'count' => count($reach['months']),
            'monthly' => $monthly, 'estimate' => round($monthly * $months, 2), 'currency' => (string) ($compare['currency'] ?? $proposal['currency']),
            'through_label' => Carbon::parse($reach['through'])->format('j M Y'),
        ];
    }

    /** "Print breakup": the proposal's salary annexure as a printable page in the letter studio's layout (audited). */
    public static function printProposal(int $employeeId, array $state, string $purpose = 'assign'): ?StreamedResponse
    {
        $user = auth()->user();
        $employee = Employee::query()->with('person')->whereKey($employeeId)->first();
        abort_unless($employee !== null && $user->hasPermission('compensation.propose') && app(AccessScopes::class)->allows($user, $employee), 403);
        $assignments = app(SalaryAssignments::class);
        try {
            $resolved = app(SalaryRevisions::class)->resolve($employee, self::forPurpose($employee, $state, $purpose));
            $proposal = $assignments->check($employee, $resolved['input'], $user);
            $segment = $assignments->segment($employee, $proposal) ?? throw new RuntimeException('The structure has no approved version on the effective date.');
            $file = app(Letters::class)->breakup($employee, $segment, $user);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Breakup not printed')->body($e->getMessage())->persistent()->send();

            return null;
        }

        return response()->streamDownload(fn () => print ($file['content']), $file['name'], ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    /**
     * Review: what proposing does, as an outcome card (the change in one sentence, the structure and the CTC before →
     * after, the percentages on CTC, gross and net pay, the statutory details, what comes next) — or why the proposal
     * would be refused.
     *
     * @param  array<string, mixed>  $state
     */
    public static function reviewOutcome(Employee $employee, array $state, string $purpose = 'assign'): Outcome
    {
        $user = auth()->user();
        $outcome = Outcome::make('What happens when you propose');
        $state = self::forPurpose($employee, $state, $purpose);
        try {
            if (($refusal = app(SalaryAssignments::class)->refusal($employee, $user)) !== null) {
                throw new RuntimeException($refusal);
            }
            $resolved = app(SalaryRevisions::class)->resolve($employee, $state);
            $proposal = app(SalaryAssignments::class)->check($employee, $resolved['input'], $user);
        } catch (RuntimeException $e) {
            return $outcome->data('review', 'refused')->status('blocked', 'Would be refused')
                ->headline('This proposal would be refused.')
                ->problems('blocked', 'Go back and fix this', [$e->getMessage()], 'Nothing is proposed.');
        }
        $current = app(CompensationOutput::class)->on($employee, $proposal['effective_from']);
        $structure = SalaryStructure::query()->find($proposal['salary_structure_id']);
        $change = (string) config("humiq.compensation.change_types.{$proposal['change_type']}", $proposal['change_type']);
        $from = Carbon::parse($proposal['effective_from'])->format('j M Y');
        $ctc = $proposal['currency'].' '.IndianNumber::format((float) $proposal['ctc_annual'], 2, $proposal['currency']);
        $submit = (bool) ($state['submit'] ?? true);
        $solved = $resolved['solved'];

        $outcome->data('review', 'ok')->status('clear', 'Ready to propose')
            ->headline($change.' for '.$employee->auditLabel().' from '.$from.': annual CTC '.$ctc.'.',
                $purpose === 'correct' ? 'Replaces the salary in force from its own date.' : null)
            ->fact('Change', $change)
            ->fact('Effective from', $from);
        if ($current !== null && $current->structureId !== (int) $proposal['salary_structure_id']) {
            $outcome->change('Salary structure', $current->structureCode, $structure?->name);
        } else {
            $outcome->fact('Salary structure', $structure?->name ?? '—');
        }
        if ($current !== null) {
            $outcome->change('Annual CTC', $current->currency.' '.IndianNumber::format($current->ctcAnnual, 2, $current->currency), $ctc,
                $proposal['increase_percent'] !== null ? ($proposal['increase_percent'] >= 0 ? '+' : '').$proposal['increase_percent'].'% on the CTC in force' : null);
        } else {
            $outcome->fact('Annual CTC', $ctc);
        }
        if ($solved !== null) {
            $outcome->fact('Given on', $solved['label'].': '.$solved['currency'].' '.IndianNumber::format($solved['target'], 2, $solved['currency']).($solved['basis'] === 'ctc' ? ' a year' : ' a month'),
                'The structure gives '.IndianNumber::format($solved['achieved'], 2, $solved['currency']).($solved['difference'] != 0.0 ? ' ('.($solved['difference'] > 0 ? '+' : '').IndianNumber::format($solved['difference'], 2, $solved['currency']).': the nearest its formulas come)' : '').'.');
        }

        if (($arrears = self::arrears($employee, $proposal, null)) !== null) {
            $outcome->fact('Arrears', $arrears['enabled']
                ? 'Asked before they are paid in '.$arrears['payout'].' payroll, for '.($arrears['count'] === 1 ? $arrears['first'] : $arrears['first'].' to '.$arrears['last'])
                : 'Not paid: payroll is finalised through '.$arrears['through_label'].' and back-dated arrears are off, so this date is refused',
                null);
        }

        return $outcome
            ->fact('Statutory details', ($state['change_statutory'] ?? false) ? 'Changed with this proposal' : 'Unchanged',
                ($state['change_statutory'] ?? false) ? 'Audited' : null)
            ->note($submit ? 'Other people review, approve and execute it.' : 'Saved as a draft for you to submit.', 'next', 'Next:');
    }

    /**
     * Propose the change (with the statutory details first, when asked): one compensation change, submitted for review by
     * default. Refusals come back as a notification with the reason.
     *
     * @param  array<string, mixed>  $data
     */
    public static function submit(Employee $record, array $data, string $purpose = 'assign'): ?CompensationChange
    {
        $user = auth()->user();
        $data = self::forPurpose($record, $data, $purpose);
        try {
            $change = DB::transaction(function () use ($record, $data, $user) {
                if ((bool) ($data['change_statutory'] ?? false)) {
                    if (! $user->can('updateSensitive', $record)) {
                        throw new RuntimeException(('Changing statutory details needs '.PermissionName::phrase('employee.sensitive.update').'.'));
                    }
                    app(ChangeStatutoryApplicabilityAction::class)->handle($record, array_intersect_key($data, array_flip(ChangeStatutoryApplicabilityAction::FIELDS)), $user, (string) ($data['statutory_reason'] ?? ''));
                }
                $resolved = app(SalaryRevisions::class)->resolve($record, $data);
                // Owner, 2026-11-28: ESI switched on here only for wages within the ESI ceiling, on the proposed salary.
                if ((bool) ($data['change_statutory'] ?? false) && (bool) ($data['esic_applicable'] ?? false)) {
                    self::refuseEsiAboveCeiling($record, $resolved['input'], $user);
                }

                return app(SalaryAssignments::class)->propose($record, $resolved['input'], $user, (bool) ($data['submit'] ?? true));
            });
            Notification::make()->success()
                ->title($change->status === 'submitted' ? 'Salary proposed and submitted for review' : 'Salary proposal saved as a draft')
                ->body('Reference '.$change->reference.'. Other people still decide it.')
                ->actions(CompensationChangeResource::canAccess() ? [Action::make('requests')->label('Salary structure requests')->url(CompensationChangeResource::getUrl('index'))] : [])
                ->send();

            return $change;
        } catch (RuntimeException|AuthorizationException|ValidationException $e) {
            Notification::make()->danger()->title('Salary not proposed')->body($e->getMessage())->persistent()->send();

            return null;
        }
    }

    /**
     * Refuse switching ESI on when the proposed salary's wages (under the Labour Codes) are above the ESI ceiling.
     *
     * @param  array<string, mixed>  $input  the resolved proposal input
     */
    private static function refuseEsiAboveCeiling(Employee $record, array $input, mixed $user): void
    {
        $assignments = app(SalaryAssignments::class);
        $segment = $assignments->segment($record, $assignments->check($record, $input, $user));
        if ($segment === null) {
            return; // the proposal itself is refused with its own reason
        }
        $esi = app(SalaryProposalPreview::class)->esiEligibility($record->refresh(), $segment);
        if (! $esi['eligible']) {
            throw new RuntimeException('ESI cannot be switched on for this salary: '.($esi['code'] ? 'wages under the Labour Codes' : 'ESI wages').' come to '
                .SalaryFormat::money($esi['wages'], 'INR').' a month, above the '.SalaryFormat::money($esi['ceiling'], 'INR').' ESI ceiling. Leave ESI off, or change the salary.');
        }
    }

    /**
     * An edit is a correction on the date of the salary in force, whatever the form says (the fields are read-only in the
     * browser; this is the server's word on it).
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private static function forPurpose(Employee $employee, array $state, string $purpose): array
    {
        if ($purpose !== 'correct') {
            return $state;
        }
        $base = self::base($employee);

        return ['change_type' => 'correction', 'effective_from' => $base?->effectiveFrom->toDateString()] + $state;
    }

    /** The open request of an employee (draft, submitted or under review), for the banners that say a change is waiting. */
    public static function openRequest(Employee $employee): ?CompensationChange
    {
        return CompensationChange::query()->withoutGlobalScope(AccessScope::class)->where('employee_id', $employee->id)
            ->whereIn('status', [...SalaryAssignments::OPEN, ...SalaryAssignments::DECIDED])->orderByDesc('id')->first();
    }
}
