<?php

namespace App\Filament\Pages;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\EmployeeDocumentDownloads;
use App\Domain\Employment\Actions\ChangeStatutoryIdentityAction;
use App\Domain\Employment\Actions\CorrectPlannedEmploymentAction;
use App\Domain\Employment\Exceptions\ProfileChangeRefused;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmployeePosition;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\JoinerChecks;
use App\Domain\Employment\Services\JoinerRecord;
use App\Domain\Employment\Services\ProfileChangeGuard;
use App\Domain\Employment\Services\RecruitmentDetails;
use App\Domain\Employment\Services\RecruitmentDocuments;
use App\Domain\Employment\Services\SensitiveAccessAuditor;
use App\Domain\Employment\Services\UpcomingJoiners as Joiners;
use App\Domain\Employment\Support\DetailsInWords;
use App\Domain\People\Actions\ChangeAddressAction;
use App\Domain\People\Actions\ChangeEmergencyContactAction;
use App\Domain\People\Actions\ChangeExperienceAction;
use App\Domain\People\Actions\ChangeFamilyMemberAction;
use App\Domain\People\Actions\ChangePersonRecordAction;
use App\Domain\People\Actions\ChangeQualificationAction;
use App\Domain\People\Actions\UpdatePersonAction;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Employees\Pages\CreateEmployee;
use App\Filament\Resources\Employees\RelationManagers\AddressesRelationManager;
use App\Filament\Resources\Employees\RelationManagers\DocumentsRelationManager;
use App\Filament\Resources\Employees\RelationManagers\EmergencyContactsRelationManager;
use App\Filament\Resources\Employees\RelationManagers\ExperiencesRelationManager;
use App\Filament\Resources\Employees\RelationManagers\FamilyMembersRelationManager;
use App\Filament\Resources\Employees\RelationManagers\QualificationsRelationManager;
use App\Filament\Resources\Employees\Schemas\EmployeeForm;
use App\Filament\Support\AuditReasonField;
use App\Filament\Support\ProfileChangeActions;
use App\Filament\Support\UpcomingJoinerActions;
use App\Support\Tenancy\ViewerClock;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use RuntimeException;
use UnitEnum;

/**
 * Owner, 2026-12-19: before a joiner from recruitment becomes an employee, HR checks every detail that was handed over and
 * corrects what is wrong here and then. Each section shows what HumIQ has recorded (statutory numbers whole, for those who may
 * see them) with "Correct" — the same form and governed action as on the employee's record — and "Mark as checked"
 * (JoinerChecks). Documents are verified or rejected one by one; owner, 2026-12-30: each opens beside the details, so HR
 * compares them on this page, and "Download all documents" at the top saves them together. "Mark as joined" opens once everything is checked.
 */
class CheckJoiner extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'People';

    protected static ?string $title = 'Check details';

    protected static ?string $slug = 'check-joiner';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.check-joiner';

    /** List sections: the form HR uses on the employee's record, and the action every change goes through. */
    private const LISTS = [
        'address' => [AddressesRelationManager::class, ChangeAddressAction::class],
        'emergency_contact' => [EmergencyContactsRelationManager::class, ChangeEmergencyContactAction::class],
        'family' => [FamilyMembersRelationManager::class, ChangeFamilyMemberAction::class],
        'education' => [QualificationsRelationManager::class, ChangeQualificationAction::class],
        'previous_employment' => [ExperiencesRelationManager::class, ChangeExperienceAction::class],
    ];

    #[Locked]
    public int $joinerId = 0;

    /** The document open beside the details (null = none); only ever one of documents(). */
    #[Locked]
    public ?int $viewing = null;

    private ?Employee $joiner = null;

    public static function canAccess(): bool
    {
        return UpcomingJoiners::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $employee = Employee::query()->find(request()->integer('employee'));
        abort_unless($employee !== null && UpcomingJoinerActions::seesRecruitmentDetails($employee) && app(JoinerChecks::class)->applies($employee), 404);
        $this->joinerId = (int) $employee->id;
        if ($this->reveals() && app(JoinerRecord::class)->statutoryDetail($employee) !== null) {
            app(SensitiveAccessAuditor::class)->recordView($employee, 'statutory', 'joining_check');
        }
    }

    public function getTitle(): string
    {
        return 'Check details: '.$this->joiner()->person?->display_name;
    }

    public function getSubheading(): string
    {
        $date = Joiners::expectedDate($this->joiner());

        return $this->joiner()->employee_code.($date === null ? '' : ' · joining '.$date->format('d M Y'));
    }

    /** Read again on every request, inside the viewer's access scope. */
    public function joiner(): Employee
    {
        return $this->joiner ??= Employee::query()->with('person')->findOrFail($this->joinerId);
    }

    /** @return list<array{key: string, label: string, state: string, fingerprint: ?string, by: ?string, pending: int, rows: list<array{id: ?int, values: array<string, string>}>, refusal: ?string}> */
    public function sections(): array
    {
        $checks = app(JoinerChecks::class);
        $out = [];
        foreach ($checks->sections($this->joiner()) as $key => $section) {
            $check = $section['check'];
            $out[] = ['key' => $key, 'label' => $section['label'], 'state' => $section['state'], 'fingerprint' => $section['fingerprint'], 'pending' => $section['pending'],
                'by' => $check === null ? null : ($check->checker->name ?? 'someone').' on '.$check->checked_at?->copy()->setTimezone(ViewerClock::zone())->format('d M Y, H:i'),
                'rows' => $key === JoinerChecks::DOCUMENTS ? [] : app(JoinerRecord::class)->rows($this->joiner(), $key, $this->reveals()),
                'refusal' => $key === JoinerChecks::DOCUMENTS ? null : $checks->refusal(auth()->user(), $this->joiner(), $key)];
        }

        return $out;
    }

    /** The offered pay as it was handed over (for those who may see pay): the salary itself is proposed and approved on its own. */
    public function offeredPay(): ?array
    {
        $handOver = RecruitmentHandOver::forEmployee($this->joiner());

        return $handOver === null ? null : collect(app(RecruitmentDetails::class)->sections($handOver, auth()->user()))->firstWhere('key', 'pay');
    }

    public function showsDocuments(): bool
    {
        return DocumentsRelationManager::canViewForRecord($this->joiner(), static::class);
    }

    /**
     * What recruitment sent that is not on file (yet), so that nobody is marked as joined with a letter missing unnoticed.
     *
     * @return list<array{document: string, problem: string, fetchable: bool}>
     */
    public function notReceived(): array
    {
        $handOver = $this->showsDocuments() ? RecruitmentHandOver::forEmployee($this->joiner()) : null;

        return $handOver === null ? [] : app(RecruitmentDocuments::class)->notReceived($handOver);
    }

    public function fetchDocumentsAction(): Action
    {
        return Action::make('fetchDocuments')->label('Fetch again')->icon('heroicon-m-arrow-path')->size('sm')->color('warning')
            ->visible(fn () => in_array(true, array_column($this->notReceived(), 'fetchable'), true))
            ->action(function () {
                $handOver = RecruitmentHandOver::forEmployee($this->joiner());
                $count = $handOver === null ? 0 : app(RecruitmentDocuments::class)->retry($handOver);
                Notification::make()->success()->title($count === 0 ? 'Nothing to fetch' : "{$count} being fetched")->body($count === 0 ? null : 'Open this page again in a minute.')->send();
            });
    }

    #[On(DocumentsRelationManager::CHANGED)]
    public function documentsChanged(): void
    {
        // The page counts the documents again as it renders.
    }

    /** @return Collection<int, EmployeeDocument> the current documents that have a file, in the order of the list below */
    public function documents(): Collection
    {
        return $this->showsDocuments()
            ? EmployeeDocumentDownloads::current($this->joiner())->whereNull('file_deleted_at')->with('type')->orderByDesc('id')->get()
            : new Collection;
    }

    /** Opens one document beside the details; without one, the first still to verify. */
    #[On(DocumentsRelationManager::SHOW)]
    public function showDocument(?int $id = null): void
    {
        $documents = $this->documents();
        $this->viewing = ($id === null ? $documents->firstWhere('status', 'pending') ?? $documents->first() : $documents->firstWhere('id', $id))?->id;
    }

    public function closeDocument(): void
    {
        $this->viewing = null;
    }

    public function verifyAction(): Action
    {
        return DocumentsRelationManager::verifyDocument()->size('sm')->record(fn () => $this->viewed());
    }

    public function rejectAction(): Action
    {
        return DocumentsRelationManager::rejectDocument()->size('sm')->record(fn () => $this->viewed());
    }

    private function viewed(): ?EmployeeDocument
    {
        return $this->viewing === null ? null : $this->documents()->firstWhere('id', $this->viewing);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('markJoined')->label('Mark as joined')->icon(Heroicon::OutlinedCheckBadge)
                ->visible(fn () => app(JoinerChecks::class)->open($this->joiner()) === [] && (auth()->user()?->can('transition', $this->joiner()) ?? false))
                ->url(fn () => EmployeeResource::getUrl('view', ['record' => $this->joiner(), 'action' => 'markJoined'])),
            Action::make('viewDocuments')->label('View documents')->icon(Heroicon::OutlinedEye)
                ->visible(fn () => $this->viewing === null && $this->documents()->isNotEmpty())
                ->action(fn () => $this->showDocument()),
            DocumentsRelationManager::downloadAll(fn () => $this->joiner())->visible(fn () => $this->documents()->isNotEmpty()),
            UpcomingJoinerActions::changeJoiningDate()->record(fn () => $this->joiner())->after(fn () => $this->joiner = null),
            UpcomingJoinerActions::detailsFromRecruitment()->label('As recruitment sent it')->record(fn () => $this->joiner()),
            Action::make('open')->label('Open employee')->icon(Heroicon::OutlinedArrowTopRightOnSquare)->color('gray')
                ->url(fn () => EmployeeResource::getUrl('view', ['record' => $this->joiner()])),
        ];
    }

    /** Arguments: seen = section => the fingerprint of what the page showed. */
    public function confirmChecksAction(): Action
    {
        return Action::make('confirmChecks')->label(fn (array $arguments) => count((array) ($arguments['seen'] ?? [])) > 1 ? 'Mark all as checked' : 'Mark as checked')
            ->icon('heroicon-m-check')->size('sm')->color('success')
            ->requiresConfirmation(fn (array $arguments) => count((array) ($arguments['seen'] ?? [])) > 1)
            ->modalDescription(fn (array $arguments) => count((array) ($arguments['seen'] ?? [])) < 2 ? null : 'You have checked these and they are correct: '.implode(', ', array_map(JoinerChecks::label(...), array_keys((array) ($arguments['seen'] ?? [])))).'.')
            ->action(function (array $arguments) {
                try {
                    $labels = app(JoinerChecks::class)->confirm($this->joiner(), array_map(strval(...), (array) ($arguments['seen'] ?? [])), auth()->user());
                    Notification::make()->success()->title(implode(', ', $labels).' checked')->send();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title('Not marked as checked')->body($e->getMessage())->send();
                }
            });
    }

    /** Arguments: section, and id for an entry of a list. */
    public function correctAction(): Action
    {
        // An edit like any other here: any step can be opened, and Review shows what changed, before → after.
        return EditAction::make('correct')->modelLabel('details')->label('Correct')->icon('heroicon-m-pencil-square')->size('sm')->color('gray')
            ->visible(fn (array $arguments) => $this->may('update', $arguments['section'] ?? null))
            ->record(fn (array $arguments) => $this->subject($arguments))
            ->modalHeading(fn (array $arguments) => 'Correct: '.JoinerChecks::label((string) ($arguments['section'] ?? '')))
            ->modalWidth('4xl')->modalSubmitActionLabel('Save correction')->successNotification(null)
            ->fillForm(fn (array $arguments) => $this->formState($arguments))
            ->schema(fn (array $arguments, Schema $schema) => $this->correctionForm((string) ($arguments['section'] ?? ''), $schema))
            ->action(function (array $arguments, array $data) {
                $reason = AuditReasonField::extract($data) ?? 'Corrected while checking the details from recruitment';
                $this->saveCorrection((string) ($arguments['section'] ?? ''), $this->subject($arguments), $data, $reason);
                $this->joiner = null;
                Notification::make()->success()->title('Corrected')->body('Mark the section as checked when all of it is right.')->send();
            });
    }

    /** Arguments: section (a list). */
    public function addEntryAction(): Action
    {
        return Action::make('addEntry')->label('Add')->icon('heroicon-m-plus')->size('sm')->color('gray')
            ->visible(fn (array $arguments) => isset(self::LISTS[$arguments['section'] ?? '']) && $this->may('create', $arguments['section']))
            ->modalHeading(fn (array $arguments) => 'Add: '.JoinerChecks::label((string) ($arguments['section'] ?? '')))
            ->modalWidth('4xl')->modalSubmitActionLabel('Add')
            ->schema(fn (array $arguments, Schema $schema) => $this->correctionForm((string) ($arguments['section'] ?? ''), $schema))
            ->action(function (array $arguments, array $data) {
                $reason = AuditReasonField::extract($data) ?? 'Added while checking the details from recruitment';
                ProfileChangeActions::run(fn () => $this->change((string) $arguments['section'])->add($this->joiner(), $data, auth()->user(), $reason));
                Notification::make()->success()->title('Added')->send();
            });
    }

    /** Arguments: section (a list) and id. */
    public function removeEntryAction(): Action
    {
        return Action::make('removeEntry')->label('Remove')->icon('heroicon-m-trash')->size('sm')->color('gray')->requiresConfirmation()
            ->visible(fn (array $arguments) => isset(self::LISTS[$arguments['section'] ?? '']) && $this->may('delete', $arguments['section']))
            ->schema([AuditReasonField::make()])
            ->action(function (array $arguments, array $data) {
                $reason = AuditReasonField::extract($data) ?? 'Removed while checking the details from recruitment';
                $entry = $this->subject($arguments);
                abort_if($entry === null, 404);
                ProfileChangeActions::run(function () use ($arguments, $entry, $reason) {
                    $this->change((string) $arguments['section'])->remove($this->joiner(), $entry, auth()->user(), $reason);
                });
                Notification::make()->success()->title('Removed')->send();
            });
    }

    private function reveals(): bool
    {
        return auth()->user()?->hasPermission('employee.sensitive.view') ?? false;
    }

    /** What offers the buttons; the actions behind them decide again. */
    private function may(string $ability, ?string $section): bool
    {
        $user = auth()->user();
        if ($user === null || $section === null || ! app(JoinerChecks::class)->applies($this->joiner())) {
            return false;
        }

        return match ($section) {
            'employment' => $user->can('assignPosition', $this->joiner()),
            'statutory' => $user->can('updateSensitive', $this->joiner()),
            default => $user->hasPermission('employee.'.$ability),
        };
    }

    /** @param  array<string, mixed>  $arguments  the record a correction is about (an entry only when it is this person's) */
    private function subject(array $arguments): ?Model
    {
        $section = (string) ($arguments['section'] ?? '');

        return match (true) {
            isset(self::LISTS[$section]) => app(JoinerRecord::class)->entries($this->joiner(), $section)->firstWhere('id', (int) ($arguments['id'] ?? 0)),
            $section === 'personal' => $this->joiner()->person,
            default => $this->joiner(),
        };
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function formState(array $arguments): array
    {
        $record = app(JoinerRecord::class);

        return match ($arguments['section'] ?? null) {
            'employment' => array_intersect_key($record->plannedPosition($this->joiner())?->getAttributes() ?? [], EmployeePosition::DIMENSIONS)
                + ['manager_id' => $record->plannedManager($this->joiner())?->id, 'shift_id' => $record->plannedShift($this->joiner())?->id],
            'statutory' => $record->statutoryDetail($this->joiner())?->only(ChangeStatutoryIdentityAction::FIELDS) ?? [],
            default => $this->subject($arguments)?->attributesToArray() ?? [],
        };
    }

    private function correctionForm(string $section, Schema $schema): Schema
    {
        if (isset(self::LISTS[$section])) {
            /** @var RelationManager $manager */
            $manager = new (self::LISTS[$section][0]);
            $form = $manager->form($schema);

            return $form->components([...$form->getComponents(withHidden: true), AuditReasonField::make()]);
        }

        return $schema->columns(2)->components([...match ($section) {
            'employment' => [
                Section::make('Position')->columns(2)->columnSpanFull()->schema(CreateEmployee::positionFields(required: true)),
                Section::make('Manager and shift')->columns(2)->columnSpanFull()->schema([
                    Select::make('manager_id')->label('Reports to')->searchable()->options(fn () => CreateEmployee::managerOptions($this->joinerId)),
                    Select::make('shift_id')->label('Shift')->options(fn () => Shift::query()->where('status', 'active')->orderBy('name')->get()->mapWithKeys(fn (Shift $s) => [$s->id => DetailsInWords::shift($s)])->all()),
                ]),
            ],
            'personal' => [
                Section::make('Personal details')->columns(2)->columnSpanFull()->schema(self::fieldsNamed(EmployeeForm::personalFields(), JoinerRecord::PERSONAL)),
                Section::make('Contact and experience')->columns(2)->columnSpanFull()
                    ->schema(self::fieldsNamed([...EmployeeForm::personalContactFields(), EmployeeForm::fresherField()], [...JoinerRecord::PERSONAL, 'personal_phone_country_code'])),
            ],
            'statutory' => self::fieldsNamed(EmployeeForm::statutoryFields(), ChangeStatutoryIdentityAction::FIELDS),
            default => [],
        }, AuditReasonField::make()]);
    }

    /** @param  array<string, mixed>  $data */
    private function saveCorrection(string $section, ?Model $record, array $data, string $reason): void
    {
        $user = auth()->user();
        abort_if($record === null, 404);
        ProfileChangeActions::run(function () use ($section, $record, $data, $reason, $user) {
            if (isset(self::LISTS[$section])) {
                return $this->change($section)->update($this->joiner(), $record, $data, $user, $reason);
            }
            if ($section === 'personal') {
                app(ProfileChangeGuard::class)->authorize($user, $this->joiner(), 'employee.update');

                return app(UpdatePersonAction::class)->handle($record, $data, $reason);
            }
            if ($section === 'statutory') {
                $today = app(JoinerRecord::class)->statutoryDetail($this->joiner());
                $changed = array_filter(array_intersect_key($data, array_flip(ChangeStatutoryIdentityAction::FIELDS)), fn ($v, string $f) => (string) $v !== (string) $today?->getAttribute($f), ARRAY_FILTER_USE_BOTH);

                return $changed === [] ? null : app(ChangeStatutoryIdentityAction::class)->handle($this->joiner(), $changed, $user, $reason);
            }
            abort_unless($section === 'employment', 404);
            try {
                return app(CorrectPlannedEmploymentAction::class)->handle($this->joiner(), $data, $user, $reason);
            } catch (InvalidArgumentException|RuntimeException $e) {
                // What does not apply to the company, or an employment data requirement: shown, and the form stays open.
                throw new ProfileChangeRefused($e->getMessage(), previous: $e);
            }
        });
    }

    private function change(string $section): ChangePersonRecordAction
    {
        return app(self::LISTS[$section][1]);
    }

    /**
     * @param  array<int, Component>  $components
     * @param  list<string>  $names
     * @return list<Component>
     */
    private static function fieldsNamed(array $components, array $names): array
    {
        return array_values(array_filter($components, fn (Component $c) => $c instanceof Field && in_array($c->getName(), $names, true)));
    }
}
