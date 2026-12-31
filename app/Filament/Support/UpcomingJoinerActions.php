<?php

namespace App\Filament\Support;

use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Services\DocumentRules;
use App\Domain\Documents\Services\EmployeeDocumentDownloads;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\JoinerChecks;
use App\Domain\Employment\Services\ProfileCompletionMails;
use App\Domain\Employment\Services\RecruitmentDetails;
use App\Domain\Employment\Services\SensitiveAccessAuditor;
use App\Domain\Employment\Services\UpcomingJoiners;
use App\Domain\Identity\Services\BulkInvitations;
use App\Domain\Onboarding\Support\ProfileSections;
use App\Filament\Pages\CheckJoiner;
use App\Filament\Pages\UpcomingJoiners as UpcomingJoinersPage;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

/**
 * HROne parity WO-4: the upcoming-joiner actions, on the Upcoming joiners register (each row) and on the Employee 360 (Action
 * group). Each one only calls its service, which checks the rights and the joiner's state again.
 */
final class UpcomingJoinerActions
{
    /** @return list<Action> */
    public static function all(): array
    {
        return [self::checkDetails(), self::detailsFromRecruitment(), self::changeJoiningDate(), self::markNotJoining(), self::downloadDocuments(), self::profileCompletionMail(), self::inviteToPreboarding()];
    }

    /** Owner, 2026-12-19: HR checks, and corrects, everything recruitment handed over before the person can join (JoinerChecks). */
    public static function checkDetails(): Action
    {
        return Action::make('checkDetails')->label('Check details')->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->visible(fn (?Employee $record) => $record !== null && self::seesRecruitmentDetails($record) && app(JoinerChecks::class)->applies($record))
            ->url(fn (Employee $record) => CheckJoiner::getUrl(['employee' => $record->id]));
    }

    /**
     * RMS integration, contract 1.3: everything the recruitment system handed over, in one place, for the people who bring
     * joiners in. Also on someone who has joined (or is being re-employed) through a hand-over.
     */
    public static function detailsFromRecruitment(): Action
    {
        return Action::make('detailsFromRecruitment')->label('Details from recruitment')->icon(Heroicon::OutlinedIdentification)->color('gray')
            ->visible(fn (?Employee $record) => $record !== null && (! self::isJoiner($record) || $record->source === 'rms') && self::seesRecruitmentDetails($record)
                && RecruitmentHandOver::forEmployee($record) !== null)
            ->modalHeading(fn (Employee $record) => 'Details from recruitment: '.$record->person?->display_name)
            ->modalWidth('5xl')->modalSubmitAction(false)->modalCancelActionLabel('Close')
            ->modalContent(fn (Employee $record) => self::recruitmentDetails(RecruitmentHandOver::forEmployee($record)));
    }

    /** Whoever runs joiners and may open this one. */
    public static function seesRecruitmentDetails(Employee $employee): bool
    {
        $user = auth()->user();

        return $user !== null && collect(UpcomingJoinersPage::JOINER_PERMISSIONS)->contains(fn (string $p) => $user->hasPermission($p)) && $user->can('view', $employee);
    }

    /** The hand-over in words; seeing the statutory numbers on it is itself audited. */
    public static function recruitmentDetails(RecruitmentHandOver $handOver): View
    {
        $details = app(RecruitmentDetails::class);
        if ($handOver->employee !== null && $details->showsStatutory($handOver, auth()->user())) {
            app(SensitiveAccessAuditor::class)->recordView($handOver->employee, 'statutory', 'recruitment_details');
        }

        return view('filament.employees.recruitment-details', ['sections' => $details->sections($handOver, auth()->user())]);
    }

    /**
     * HCM programme (pre-boarding access): a sign-in before joining day, sent to the work e-mail or, without one, the
     * personal e-mail. Until joining it opens only the pre-boarding pages (unless the organisation lets roles decide).
     */
    public static function inviteToPreboarding(): Action
    {
        return Action::make('inviteToPreboarding')->label('Invite to pre-boarding')->icon(Heroicon::OutlinedKey)->color('gray')
            ->visible(fn (?Employee $record) => self::isJoiner($record) && $record->user_id === null && (auth()->user()?->hasPermission('user.create') ?? false))
            ->requiresConfirmation()
            ->modalHeading(fn (Employee $record) => 'Invite '.$record->person?->display_name.' to pre-boarding')
            ->modalSubmitActionLabel('Send invitation')
            ->action(fn (Employee $record) => ServiceDeskActions::run(
                // The Employee role, as every other invitation gives (launch closure 2026-12-17: without it the joiner's sign-in
                // held no permission at all and My profile answered 403); pre-boarding still caps what it allows until joining.
                fn () => app(BulkInvitations::class)->invite($record, auth()->user(), ['roles' => app(BulkInvitations::class)->defaultRoleIds(auth()->user())], 'Pre-boarding invitation'),
                fn (string $message) => $message,
            ));
    }

    private static function isJoiner(?Employee $record): bool
    {
        return $record !== null && $record->lifecycle_state->isPreJoining();
    }

    public static function changeJoiningDate(): Action
    {
        return Action::make('changeJoiningDate')->label('Change joining date')->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (?Employee $record) => self::isJoiner($record) && (auth()->user()?->can('transition', $record) ?? false))
            ->modalHeading(fn (Employee $record) => 'Change the joining date of '.$record->person?->display_name)
            ->modalDescription(fn (Employee $record) => 'Now expected on '.(UpcomingJoiners::expectedDate($record)?->format('d M Y') ?? 'no date').'. Probation and onboarding dates move with it.')
            ->modalSubmitActionLabel('Change date')
            ->schema([
                DatePicker::make('joining_date')->label('New joining date')->native(false)->required()
                    ->defaultFocusedDate(fn (Employee $record) => UpcomingJoiners::expectedDate($record)),
                Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(3),
            ])
            ->action(fn (Employee $record, array $data) => ServiceDeskActions::run(
                fn () => app(UpcomingJoiners::class)->changeJoiningDate($record, (string) $data['joining_date'], (string) $data['reason'], auth()->user()),
                fn (array $result) => 'Joining date changed to '.UpcomingJoiners::expectedDate($result['employee'])?->format('d M Y').($result['onboarding_items'] > 0 ? ' · '.$result['onboarding_items'].' onboarding item(s) rescheduled' : ''),
            ));
    }

    public static function markNotJoining(): Action
    {
        return Action::make('markNotJoining')->label('Mark as not joining')->icon(Heroicon::OutlinedUserMinus)->color('danger')
            ->visible(fn (?Employee $record) => self::isJoiner($record) && (auth()->user()?->can('transition', $record) ?? false))
            ->modalHeading(fn (Employee $record) => $record->person?->display_name.' is not joining')
            ->modalDescription(function (Employee $record) {
                $reportees = app(UpcomingJoiners::class)->reportees($record);

                return 'Ends their onboarding, planned position, manager and sign-in.'
                    .($reportees > 0 ? " Change the manager of {$reportees} person(s) set to report to them." : '');
            })
            ->modalSubmitActionLabel('Mark as not joining')
            ->schema([
                Select::make('reason')->label('Why are they not joining?')->required()->native(false)->options(fn () => app(UpcomingJoiners::class)->reasons()),
                Textarea::make('note')->label('Note')->rows(3)->maxLength(500)->helperText('Required for "Other".'),
            ])
            ->action(fn (Employee $record, array $data) => ServiceDeskActions::run(
                fn () => app(UpcomingJoiners::class)->markNotJoining($record, (string) $data['reason'], $data['note'] ?? null, auth()->user()),
                'Marked as not joining',
            ));
    }

    public static function downloadDocuments(): Action
    {
        return Action::make('downloadAllDocuments')->label('Download all documents')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->visible(fn (?Employee $record) => $record !== null && EmployeeDocumentDownloads::mayDownload(auth()->user()) && (auth()->user()?->can('view', $record) ?? false))
            ->requiresConfirmation()
            ->modalHeading('Download all documents')
            ->modalDescription('You get a private link for a limited time, and downloads are recorded.')
            ->modalSubmitActionLabel('Prepare the zip')
            ->action(fn (Employee $record) => ServiceDeskActions::run(
                fn () => app(EmployeeDocumentDownloads::class)->request(auth()->user(), $record),
                'Preparing the zip: you will be notified when it is ready',
            ));
    }

    public static function profileCompletionMail(): Action
    {
        return Action::make('profileCompletionMail')->label('Send profile-completion mail')->icon(Heroicon::OutlinedEnvelope)->color('gray')
            ->visible(fn (?Employee $record) => self::isJoiner($record) && ProfileCompletionMails::mayUse(auth()->user()) && (auth()->user()?->can('view', $record) ?? false))
            ->modalHeading(fn (Employee $record) => 'Ask '.$record->person?->display_name.' to complete their profile')
            ->modalSubmitActionLabel('Send')
            ->fillForm(fn (Employee $record) => [
                'sections' => array_keys(app(UpcomingJoiners::class)->missingProfileSections($record)),
                'documents' => app(DocumentRules::class)->missing($record, 'onboarding')->modelKeys(),
                'to' => ['personal'],
            ])
            ->steps([
                Step::make('What is missing')->schema([
                    CheckboxList::make('sections')->label('Details to send')->columns(2)
                        ->options(fn () => collect((array) config('humiq.lifecycle.joiners.profile_sections', []))->mapWithKeys(fn ($s) => [$s => ProfileSections::label((string) $s)])->all()),
                    CheckboxList::make('documents')->label('Documents to send')->columns(2)->searchable()
                        ->options(fn () => DocumentType::query()->where('status', 'active')->orderBy('name')->limit(200)->pluck('name', 'id')->all()),
                ]),
                Step::make('Message')->schema([
                    Text::make('Uses the "'.ProfileCompletionMails::TEMPLATE_KEY.'" template when you have one.'),
                    CheckboxList::make('to')->label('Send to')->required()->options(ProfileCompletionMails::RECIPIENTS),
                    Select::make('cc')->label('Copy to colleagues')->multiple()->searchable()
                        ->getSearchResultsUsing(fn (string $search) => Employee::query()->employed()->whereNotNull('work_email')
                            ->where(fn ($q) => $q->where('employee_code', 'like', "%{$search}%")->orWhereHas('person', fn ($p) => $p->where('first_name', 'like', "%{$search}%")->orWhere('last_name', 'like', "%{$search}%")))
                            ->with('person')->limit(20)->get()->mapWithKeys(fn (Employee $e) => [$e->id => ($e->person?->display_name ?? $e->employee_code).' · '.$e->employee_code])->all())
                        ->getOptionLabelsUsing(fn (array $values) => Employee::query()->whereKey($values)->with('person')->get()->mapWithKeys(fn (Employee $e) => [$e->id => ($e->person?->display_name ?? $e->employee_code).' · '.$e->employee_code])->all()),
                    Toggle::make('copy_to_me')->label('Send me a copy'),
                    Textarea::make('note')->label('Add a note to the mail')->rows(3)->maxLength(2000),
                ]),
            ])
            ->action(fn (Employee $record, array $data) => ServiceDeskActions::run(
                fn () => app(ProfileCompletionMails::class)->send($record, auth()->user(), (array) ($data['sections'] ?? []), (array) ($data['documents'] ?? []), (array) ($data['to'] ?? ['personal']),
                    $data['note'] ?? null, (array) ($data['cc'] ?? []), (bool) ($data['copy_to_me'] ?? false)),
                fn (int $sent) => $sent === 1 ? 'Profile-completion mail queued' : "{$sent} e-mails queued",
            ));
    }
}
