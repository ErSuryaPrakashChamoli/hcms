<?php

namespace App\Domain\Letters\Listeners;

use App\Domain\Compensation\Contracts\CompensationOutput;
use App\Domain\Compensation\Events\CompensationEvent;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Events\EmploymentEvent;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterTemplate;
use App\Domain\Letters\Services\LetterContext;
use App\Domain\Letters\Services\Letters;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Numbering\NumberSeries;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * HCM programme (capability row B): letters drafted when a change is applied, each behind its organisation setting (off
 * by default). A promotion applied (employee.promoted, from any path) drafts a letter from the active "Promotion" template;
 * a pay change scheduled (compensation.change.scheduled, not a hire, rehire or correction; quiet bulk cycles raise none)
 * drafts one from the active "Increment" template, with salary.* as from its effective date. Drafted only after the change
 * is saved, through Letters::generate (approval as the template says); never issued, e-mailed or shown to the employee
 * here. One letter per change; a missing template or a failure never touches the change.
 *
 * Extra values (typed-in variables): {{ promotion.effective_date }}, {{ promotion.designation }}, {{ promotion.grade }},
 * {{ promotion.level }}, {{ promotion.department }}, {{ promotion.previous_designation }}; {{ revision.effective_date }},
 * {{ revision.reference }}, {{ revision.previous_ctc_annual }}, {{ revision.new_ctc_annual }}, {{ revision.increase_percent }}.
 */
final class DraftChangeLetters
{
    public const PROCESS_PROMOTION = 'promotion';

    public const PROCESS_REVISION = 'salary_revision';

    /** Compensation change types that are not a revision of pay in force. */
    private const NOT_REVISIONS = ['hire', 'rehire', 'correction'];

    public function __construct(private readonly SettingsRepository $settings, private readonly CompensationOutput $compensation) {}

    public function onEmployment(EmploymentEvent $event): void
    {
        if ($event->name !== 'employee.promoted' || ! $event->subject instanceof EmployeePosition || ! $this->on('letters.draft_on_promotion')) {
            return;
        }
        $employee = $event->employee;
        $position = $event->subject;
        $actor = $this->actor();
        DB::afterCommit(fn () => $this->draft('promotion', self::PROCESS_PROMOTION, $employee, $position, $actor, fn () => $this->promotionValues($employee, $position)));
    }

    public function onCompensation(CompensationEvent $event): void
    {
        if ($event->name !== 'compensation.change.scheduled' || $event->employee === null || in_array($event->context['change_type'] ?? null, self::NOT_REVISIONS, true)
            || blank($event->context['effective_date'] ?? null) || ! $this->on('letters.draft_on_salary_revision')) {
            return;
        }
        $employee = $event->employee;
        $change = $event->subject;
        $context = $event->context;
        $actor = $this->actor();
        DB::afterCommit(fn () => $this->draft('increment', self::PROCESS_REVISION, $employee, $change, $actor, fn () => $this->revisionValues($employee, $context)));
    }

    /** @param  Closure(): array<string, mixed>  $values */
    private function draft(string $type, string $process, Employee $employee, Model $source, ?User $actor, Closure $values): ?Letter
    {
        try {
            $template = $this->template($type, $employee);
            if ($template === null) {
                return null;
            }
            $drafted = Letter::query()->withoutGlobalScope(AccessScope::class)->where('source_type', $source->getMorphClass())->where('source_id', $source->getKey())
                ->where('process', $process)->exists();

            return $drafted ? null : app(Letters::class)->generate($template, $employee, $values(), $actor, $source, process: $process);
        } catch (Throwable $e) {
            report($e); // the change stands; HR can still generate the letter by hand

            return null;
        }
    }

    /** The first active template of the type used by the employee's company. */
    private function template(string $type, Employee $employee): ?LetterTemplate
    {
        $owner = NumberSeries::companyOf($employee);

        return LetterTemplate::query()->where('status', 'active')->where('type', $type)->orderBy('id')->get()
            ->first(fn (LetterTemplate $template) => $owner === null || app(EntityApplicability::class)->appliesTo($template, $owner));
    }

    /** @return array{promotion: array<string, mixed>} */
    private function promotionValues(Employee $employee, EmployeePosition $position): array
    {
        $position->loadMissing(['designation', 'grade', 'level', 'department']);
        $previous = EmployeePosition::query()->withoutGlobalScope(AccessScope::class)->with('designation')->where('employee_id', $employee->id)
            ->where('effective_from', '<', $position->effective_from)->orderByDesc('effective_from')->orderByDesc('id')->first();

        return ['promotion' => [
            'effective_date' => $position->effective_from, 'designation' => $position->designation?->name, 'grade' => $position->grade?->name,
            'level' => $position->level?->name, 'department' => $position->department?->name, 'previous_designation' => $previous?->designation?->name,
        ]];
    }

    /**
     * @param  array<string, scalar|null>  $context
     * @return array<string, mixed> revision.* and salary.* as from the effective date
     */
    private function revisionValues(Employee $employee, array $context): array
    {
        $on = Carbon::parse((string) $context['effective_date'])->startOfDay();
        $new = $this->compensation->forPayroll($employee, $on, $on)->last();
        $day = $on->copy()->subDay();
        $old = $this->compensation->forPayroll($employee, $day, $day)->last();
        $newCtc = $new?->compensation->ctcAnnual;
        $oldCtc = $old?->compensation->ctcAnnual;

        return ['revision' => [
            'effective_date' => $on, 'reference' => $context['reference'] ?? null,
            'previous_ctc_annual' => $oldCtc !== null ? number_format((float) $oldCtc, 2) : null,
            'new_ctc_annual' => $newCtc !== null ? number_format((float) $newCtc, 2) : null,
            'increase_percent' => $oldCtc > 0 && $newCtc !== null ? rtrim(rtrim(number_format(($newCtc - $oldCtc) / $oldCtc * 100, 2), '0'), '.') : null,
        ]] + ($new !== null ? ['salary' => app(LetterContext::class)->salaryFor($employee, $new, $on)] : []);
    }

    private function on(string $key): bool
    {
        return in_array($this->settings->get($key, false), [true, 1, '1', 'true'], true);
    }

    private function actor(): ?User
    {
        $user = auth()->user();

        return $user instanceof User ? $user : null;
    }
}
