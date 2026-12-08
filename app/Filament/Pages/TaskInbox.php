<?php

namespace App\Filament\Pages;

use App\Domain\Experience\Services\ApprovalCenter;
use App\Domain\Experience\Services\UnifiedInbox;
use App\Domain\Experience\Support\InboxActions;
use App\Domain\Identity\Models\User;
use App\Domain\Onboarding\Models\OnboardingTask;
use App\Domain\Workflow\Enums\TaskStatus;
use App\Domain\Workflow\Models\RequestReturn;
use App\Domain\Workflow\Models\WorkflowTask;
use App\Domain\Workflow\Services\InboxArchives;
use App\Domain\Workflow\Services\RequestReturns;
use App\Domain\Workflow\Services\SystemTasks;
use App\Domain\Workflow\Services\TaskDelegations;
use App\Filament\Resources\WorkflowInstances\WorkflowInstanceResource;
use App\Filament\Support\OnboardingTaskActions;
use App\Filament\Support\TaskActions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use UnitEnum;

/**
 * "Needs attention" (§57): the work waiting for me to do. Owner, 2026-12-08: approvals (workflow approval steps included)
 * are the Inbox's; this page holds workflow task steps, the person's own to-dos, onboarding tasks, requests sent back to
 * them and system tasks closed as not relevant. Nothing is listed in both ("All open tasks", an oversight list for
 * reassigning, still shows every open step).
 */
class TaskInbox extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInbox;

    protected static string|UnitEnum|null $navigationGroup = 'Workflows';

    protected static ?string $navigationLabel = 'Task inbox';

    protected static ?string $title = 'My tasks';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.task-inbox';

    public ?string $activeTab = 'mine';

    public static function canAccess(): bool
    {
        return auth()->user()?->can('task.view') || auth()->user()?->can('task.view_all');
    }

    /** HROne setup parity P3: a notification about a request sent back opens the "Sent back to me" tab (?tab=returned). */
    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (request()->query('tab') === 'returned') {
            $this->activeTab = 'returned';
        }
    }

    public static function getNavigationBadge(): ?string
    {
        $user = auth()->user();

        if ($user === null) {
            return null;
        }

        $count = self::todos(self::waitingFor(WorkflowTask::query(), $user))->count()
            + OnboardingTask::query()->where('status', 'pending')->actionableBy($user)->count();

        return $count > 0 ? (string) $count : null;
    }

    public function table(Table $table): Table
    {
        if ($this->activeTab === 'onboarding') {
            return $this->onboardingTable($table);
        }
        if ($this->activeTab === 'returned') {
            return $this->returnedTable($table);
        }
        if ($this->activeTab === 'archived') {
            return $this->archivedTable($table);
        }
        if ($this->activeTab === 'todo') {
            return $this->todoTable($table);
        }
        if ($this->activeTab === 'not_relevant') {
            return $this->notRelevantTable($table);
        }

        return $table
            ->query(fn (): Builder => $this->baseQuery())
            ->columns([
                TextColumn::make('title')->weight('medium')->wrap()->description(fn (WorkflowTask $record) => $record->instructions),
                TextColumn::make('instance.workflow.name')->label('Workflow'),
                TextColumn::make('instance.subject_label')->label('About')->placeholder('—'),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('assignee')->label('Assigned to')->state(fn (WorkflowTask $record) => $record->assigneeLabel())->visible(fn () => $this->activeTab === 'all'),
                TextColumn::make('due_at')->dateTime()->placeholder('—')->sortable()->color(fn (WorkflowTask $record) => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('status')->badge(),
                TextColumn::make('created_at')->label('Raised')->since()->sortable(),
            ])
            ->defaultSort('due_at')
            ->recordActions([
                ...TaskActions::forTable(),
                // §20.2.1 #27: a system task closed as not relevant, with a reason (task.ignore; audited; restorable).
                Action::make('notRelevant')->label('Not relevant')->icon('heroicon-m-no-symbol')->color('gray')
                    ->visible(fn (WorkflowTask $record) => $this->activeTab === 'mine' && app(SystemTasks::class)->mayIgnore(auth()->user(), $record))
                    ->schema([Textarea::make('reason')->label('Why is this task not relevant?')->required()->maxLength(SystemTasks::REASON_MAX)])
                    ->action(function (WorkflowTask $record, array $data) {
                        try {
                            app(SystemTasks::class)->ignore(auth()->user(), $record, (string) $data['reason']);
                            Notification::make()->success()->title('Marked not relevant')->send();
                        } catch (AuthorizationException|InvalidArgumentException|RuntimeException $e) {
                            Notification::make()->danger()->title('Not done')->body($e->getMessage())->send();
                        }
                    }),
                Action::make('open')->label('Open run')->icon('heroicon-m-arrow-top-right-on-square')->color('gray')
                    ->url(fn (WorkflowTask $record) => WorkflowInstanceResource::getUrl('view', ['record' => $record->workflow_instance_id]))
                    ->visible(fn () => auth()->user()->can('workflow.view')),
                // HROne setup parity P4 (Move to archive): hide a waiting task from this inbox (it stays pending).
                Action::make('archive')->label('Archive')->icon('heroicon-m-archive-box')->color('gray')
                    ->visible(fn (WorkflowTask $record) => $this->activeTab === 'mine' && $record->status === TaskStatus::Pending && in_array('workflow_task', app(InboxArchives::class)->manualKinds(), true))
                    ->action(function (WorkflowTask $record) {
                        $item = app(ApprovalCenter::class)->find(auth()->user(), 'workflow_task:'.$record->id);
                        try {
                            $item !== null ? app(InboxArchives::class)->archive(auth()->user(), $item) : throw new RuntimeException('This task is no longer waiting for you.');
                            Notification::make()->success()->title('Archived')->send();
                        } catch (AuthorizationException|RuntimeException $e) {
                            Notification::make()->danger()->title('Not archived')->body($e->getMessage())->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Nothing needs your attention');
    }

    private function onboardingTable(Table $table): Table
    {
        $user = auth()->user();

        return $table
            ->query(fn (): Builder => OnboardingTask::query()->with(['plan.employee.person', 'owner', 'ownerRole'])->where('status', 'pending')->actionableBy($user))
            ->columns([
                TextColumn::make('title')->weight('medium')->wrap()->description(fn (OnboardingTask $record) => $record->description),
                TextColumn::make('plan.employee.person.display_name')->label('For'),
                TextColumn::make('phase')->badge()->color('gray')->formatStateUsing(fn (string $state) => config("humiq.onboarding.phases.{$state}.label", $state)),
                TextColumn::make('type')->badge()->formatStateUsing(fn (string $state) => config("humiq.onboarding.item_types.{$state}", $state)),
                TextColumn::make('due_on')->date()->placeholder('—')->sortable()->color(fn (OnboardingTask $record) => $record->isOverdue() ? 'danger' : null),
            ])
            ->defaultSort('due_on')
            ->recordActions(OnboardingTaskActions::forTable())
            ->emptyStateHeading('No onboarding tasks for you');
    }

    /**
     * HROne setup parity P3 (Send back): requests an approver returned to this person — workflow runs they started and
     * their own leave, time office, loan and claim requests — to answer and resubmit, or to discuss first.
     */
    private function returnedTable(Table $table): Table
    {
        $user = auth()->user();
        $kinds = ApprovalCenter::kinds();

        return $table
            ->query(fn (): Builder => RequestReturn::query()->with('returner')->whereKey(app(RequestReturns::class)->waitingFor($user)->modelKeys()))
            ->columns([
                TextColumn::make('kind')->label('Request')->formatStateUsing(fn (string $state) => $kinds[$state] ?? $state)->description(fn (RequestReturn $record) => $record->subject_label)->wrap(),
                TextColumn::make('returner.name')->label('Sent back by'),
                TextColumn::make('note')->label('What to change')->wrap(),
                TextColumn::make('returned_at')->label('Sent back')->since()->sortable(),
            ])
            ->defaultSort('returned_at', 'desc')
            ->recordActions([
                Action::make('resubmit')->label('Resubmit')->icon('heroicon-m-arrow-uturn-right')->color('success')
                    ->schema([Textarea::make('response')->label('Your answer (the approver sees it)')->maxLength(2000)])
                    ->action(function (RequestReturn $record, array $data) {
                        try {
                            app(RequestReturns::class)->resubmit($record, auth()->user(), $data['response'] ?? null);
                            Notification::make()->success()->title('Resubmitted')->send();
                        } catch (AuthorizationException|RuntimeException $e) {
                            Notification::make()->danger()->title('Not resubmitted')->body($e->getMessage())->send();
                        }
                    }),
                Action::make('discussion')->label('Discussion')->icon('heroicon-m-chat-bubble-left-right')->color('gray')
                    ->visible(fn (RequestReturn $record) => InboxActions::enabled('discussion', $record->kind))
                    ->url(fn (RequestReturn $record) => RequestDiscussion::getUrl(['return' => $record->id])),
            ])
            ->emptyStateHeading('Nothing was sent back to you');
    }

    /** HROne setup parity P4: workflow tasks the person archived that still wait, with Restore. */
    private function archivedTable(Table $table): Table
    {
        $ids = self::archivedTaskIds(auth()->user());

        return $table
            ->query(fn (): Builder => self::todos(WorkflowTask::query()->with(['instance.workflow'])->where('status', TaskStatus::Pending)->whereIn('id', $ids === [] ? [0] : $ids)))
            ->columns([
                TextColumn::make('title')->weight('medium')->wrap(),
                TextColumn::make('instance.workflow.name')->label('Workflow'),
                TextColumn::make('instance.subject_label')->label('About')->placeholder('—'),
                TextColumn::make('due_at')->dateTime()->placeholder('—')->sortable(),
                TextColumn::make('created_at')->label('Raised')->since()->sortable(),
            ])
            ->defaultSort('due_at')
            ->recordActions([
                Action::make('restore')->label('Restore')->icon('heroicon-m-arrow-uturn-left')->color('gray')
                    ->action(function (WorkflowTask $record) {
                        try {
                            app(InboxArchives::class)->restore(auth()->user(), 'workflow_task:'.$record->id, 'workflow_task');
                            Notification::make()->success()->title('Restored')->send();
                        } catch (RuntimeException $e) {
                            Notification::make()->danger()->title('Not restored')->body($e->getMessage())->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Nothing archived');
    }

    /** The person's own to-dos: policy acknowledgements, surveys, feedback, reviews, tickets … (UnifiedInbox::todos). */
    private function todoTable(Table $table): Table
    {
        return $table
            ->records(fn (?string $search) => app(UnifiedInbox::class)->todos(auth()->user())
                ->filter(fn ($entry) => blank($search) || str_contains((string) ($entry->meta['haystack'] ?? ''), mb_strtolower((string) $search)))
                ->mapWithKeys(fn ($entry) => [$entry->id => ['title' => $entry->title, 'type' => $entry->facetLabel, 'about' => $entry->subject, 'due_at' => $entry->dueAt, 'url' => $entry->url]])
                ->all())
            ->columns([
                TextColumn::make('title')->weight('medium')->wrap()->searchable(),
                TextColumn::make('type')->badge()->color('gray'),
                TextColumn::make('about')->label('About')->placeholder('—'),
                TextColumn::make('due_at')->label('Due')->dateTime()->placeholder('—')->color(fn (array $record) => $record['due_at']?->isPast() ? 'danger' : null),
            ])
            ->recordUrl(fn (array $record) => $record['url'])
            ->paginated([25, 50, 'all'])
            ->emptyStateHeading('Nothing to do');
    }

    /** §20.2.1 #27: system tasks of the person's closed as not relevant in the last SystemTasks::LIST_DAYS days, to bring back. */
    private function notRelevantTable(Table $table): Table
    {
        $ids = app(SystemTasks::class)->notRelevantFor(auth()->user())->modelKeys();

        return $table
            ->query(fn (): Builder => WorkflowTask::query()->with(['instance.workflow', 'completer'])->whereKey($ids === [] ? [0] : $ids))
            ->columns([
                TextColumn::make('title')->weight('medium')->wrap(),
                TextColumn::make('instance.workflow.name')->label('Workflow'),
                TextColumn::make('instance.subject_label')->label('About')->placeholder('—'),
                TextColumn::make('note')->label('Reason')->wrap(),
                TextColumn::make('completer.name')->label('Closed by'),
                TextColumn::make('completed_at')->label('Closed')->since()->sortable(),
            ])
            ->defaultSort('completed_at', 'desc')
            ->recordActions([
                Action::make('restore')->label('Bring back')->icon('heroicon-m-arrow-uturn-left')->color('gray')
                    ->visible(fn (WorkflowTask $record) => app(SystemTasks::class)->mayRestore(auth()->user(), $record))
                    ->schema([Textarea::make('note')->label('Note')->maxLength(SystemTasks::REASON_MAX)])
                    ->action(function (WorkflowTask $record, array $data) {
                        try {
                            app(SystemTasks::class)->restore(auth()->user(), $record, filled($data['note'] ?? null) ? (string) $data['note'] : null);
                            Notification::make()->success()->title('Back in your tasks')->send();
                        } catch (AuthorizationException|InvalidArgumentException|RuntimeException $e) {
                            Notification::make()->danger()->title('Not restored')->body($e->getMessage())->send();
                        }
                    }),
            ])
            ->emptyStateHeading('Nothing marked not relevant');
    }

    /** Workflow steps that are work to do: approval steps are decided in the Inbox. */
    public static function todos(Builder $query): Builder
    {
        return $query->where('type', '!=', 'approval');
    }

    /**
     * Pending workflow tasks waiting for the person: theirs (or their roles'), those a colleague out of office delegated
     * to them (HROne setup parity P4), less those they archived. With delegation and archiving off, exactly as before.
     */
    public static function waitingFor(Builder $query, User $user): Builder
    {
        $delegated = app(TaskDelegations::class)->delegatedTasks($user);
        $query->where('status', TaskStatus::Pending);
        $query = $delegated === null ? $query->actionableBy($user) : $query->where(function (Builder $q) use ($user, $delegated) {
            $q->actionableBy($user)->orWhere(fn (Builder $d) => $delegated($d));
        });
        $archived = self::archivedTaskIds($user);

        return $archived === [] ? $query : $query->whereNotIn('id', $archived);
    }

    /** @return list<int> ids of the workflow tasks the person archived (and has not restored) */
    private static function archivedTaskIds(User $user): array
    {
        $archives = app(InboxArchives::class);
        if (! $archives->active()) {
            return [];
        }

        return collect($archives->rowsFor($user))->filter(fn ($row) => $row->item_type === 'workflow_task' && $row->restored_at === null)
            ->map(fn ($row) => (int) Str::after($row->item_id, 'workflow_task:'))->filter()->values()->all();
    }

    public function getTabs(): array
    {
        $tabs = [
            'mine' => Tab::make('Workflow tasks'),
            'todo' => Tab::make('My to-dos'),
            'onboarding' => Tab::make('Onboarding tasks'),
            'done' => Tab::make('Handled by me'),
        ];
        // HROne setup parity P3: shown while sending back is switched on, or while something is still sent back to the person.
        if (InboxActions::kinds('send_back') !== [] || RequestReturn::query()->where('status', 'open')->where('requester_id', auth()->id())->exists()) {
            $tabs['returned'] = Tab::make('Sent back to me');
        }

        if (auth()->user()->hasPermission('task.ignore') || app(SystemTasks::class)->notRelevantFor(auth()->user())->isNotEmpty()) {
            $tabs['not_relevant'] = Tab::make('Not relevant');
        }

        // HROne setup parity P4: tasks the person archived.
        if (self::archivedTaskIds(auth()->user()) !== []) {
            $tabs['archived'] = Tab::make('Archived');
        }

        if (auth()->user()->can('task.view_all')) {
            $tabs['all'] = Tab::make('All open tasks');
        }

        return $tabs;
    }

    public function setTab(string $tab): void
    {
        $this->activeTab = $tab;
        $this->resetTable();
    }

    private function baseQuery(): Builder
    {
        $user = auth()->user();
        $query = WorkflowTask::query()->with(['instance.workflow', 'assignee', 'assigneeRole']);

        // "All open tasks" oversees every open step, approvals included, so a stuck one can be reassigned.
        return match ($this->activeTab) {
            'done' => self::todos($query)->where(fn (Builder $q) => $q->where('completed_by', $user->id)->orWhere('delegate_id', $user->id)),
            'all' => $user->can('task.view_all') ? $query->where('status', TaskStatus::Pending) : $query->whereRaw('1 = 0'),
            default => self::waitingFor(self::todos($query), $user),
        };
    }
}
