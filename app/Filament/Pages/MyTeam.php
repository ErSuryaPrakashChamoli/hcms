<?php

namespace App\Filament\Pages;

use App\Domain\Attendance\Models\AttendanceRecord;
use App\Domain\Attendance\Models\AttendanceRegularisation;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\EmploymentChangeRequest;
use App\Domain\Employment\Models\TransferRequest;
use App\Domain\Experience\Services\NeedsAttention;
use App\Domain\Experience\Services\RoleLens;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Leave\Models\LeaveRequest;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Support\EmploymentChangeActions;
use App\Filament\Support\ServiceDeskActions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use UnitEnum;

/** MY TEAM (§54): today's headcount, who is present / on leave / absent, and the manager's Needs Attention. */
class MyTeam extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Me';

    protected static ?string $navigationLabel = 'My team';

    protected static ?string $title = 'My team';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.my-team';

    public static function canAccess(): bool
    {
        // UX.18: the manager lens is this very check (own record has current direct reports), already answered once
        // for the request; the navigation, the phone bar and the page asked again.
        $user = auth()->user();

        return $user !== null && app(RoleLens::class)->has($user, RoleLens::MANAGER);
    }

    public function reportIds()
    {
        return ServiceDeskActions::me()->directReports()->currentlyEffective()->pluck('employee_id');
    }

    /** @return array<string, int> */
    public function getSummary(): array
    {
        $ids = $this->reportIds();
        $today = now()->toDateString();
        $onLeave = LeaveRequest::query()->whereIn('employee_id', $ids)->where('status', 'approved')->whereDate('from_date', '<=', $today)->whereDate('to_date', '>=', $today)->count();
        $records = AttendanceRecord::query()->whereIn('employee_id', $ids)->whereDate('date', $today)->get();

        return [
            'headcount' => $ids->count(),
            'present' => $records->whereIn('status', ['present', 'half_day', 'wfh', 'on_duty', 'field_duty', 'incomplete'])->count(),
            'leave' => $onLeave,
            'absent' => $records->where('status', 'absent')->count(),
            'late' => $records->where('late_minutes', '>', 0)->count(),
            'missing_punch' => $records->where('status', 'incomplete')->count(),
            'remote' => $records->whereIn('status', ['wfh', 'on_duty', 'field_duty'])->count(),
            'regularisations_pending' => AttendanceRegularisation::query()->whereIn('employee_id', $ids)->where('status', 'pending')->count(),
            'overtime_pending' => AttendanceRecord::query()->whereIn('employee_id', $ids)->where('overtime_status', 'pending')->where('is_locked', false)->count(),
        ];
    }

    /**
     * HCM programme (row B): the promotions, transfers and manager changes this person asked for, latest first, with status.
     *
     * @return list<array{employee: ?string, change: string, from: string, status: string, color: string}>
     */
    protected function changeRequests(): array
    {
        $userId = (int) auth()->id();
        $employee = fn ($q) => $q->withoutGlobalScope(AccessScope::class)->with('person');
        $color = fn (string $status) => match ($status) {
            'approved' => 'success', 'rejected' => 'danger', 'cancelled' => 'gray', default => 'warning',
        };
        $rows = EmploymentChangeRequest::query()->withoutGlobalScope(AccessScope::class)->with(['employee' => $employee])->where('requested_by', $userId)->latest('id')->limit(20)->get()
            ->map(fn (EmploymentChangeRequest $r) => ['at' => $r->created_at, 'employee' => $r->employee?->display_name, 'change' => $r->kindLabel().' · '.$r->summary(),
                'from' => $r->effective_date->format('d M Y'), 'status' => EmploymentChangeRequest::STATUSES[$r->status] ?? $r->status, 'color' => $color((string) $r->status)]);
        $transfers = TransferRequest::query()->withoutGlobalScope(AccessScope::class)->with(['employee' => $employee])->where('requested_by', $userId)->latest('id')->limit(20)->get()
            ->map(fn (TransferRequest $r) => ['at' => $r->created_at, 'employee' => $r->employee?->display_name, 'change' => 'Transfer · '.$r->summary(),
                'from' => $r->effective_date->format('d M Y'), 'status' => TransferRequest::STATUSES[$r->status] ?? $r->status, 'color' => $color((string) $r->status)]);

        return $rows->concat($transfers)->sortByDesc('at')->take(20)->map(fn (array $row) => Arr::except($row, 'at'))->values()->all();
    }

    /** Not a public method: the browser may call those (BrowserCallableMethodsTest). */
    protected function getViewData(): array
    {
        return ['changeRequests' => $this->changeRequests()];
    }

    public function getNeedsAttention()
    {
        return app(NeedsAttention::class)->forManager(ServiceDeskActions::me(), auth()->user());
    }

    public function table(Table $table): Table
    {
        $today = now()->toDateString();

        return $table
            ->query(fn (): Builder => Employee::query()->with(['person', 'currentPosition.designation'])->whereIn('id', $this->reportIds()))
            ->columns([
                TextColumn::make('employee_code')->label('Code'),
                TextColumn::make('person.full_name')->label('Employee')->searchable(['first_name', 'last_name']),
                TextColumn::make('currentPosition.designation.name')->label('Designation')->placeholder('—'),
                TextColumn::make('lifecycle_state')->label('State')->badge()->color('gray'),
                TextColumn::make('today')->label('Today')->state(function (Employee $record) use ($today) {
                    if (LeaveRequest::query()->where('employee_id', $record->id)->where('status', 'approved')->whereDate('from_date', '<=', $today)->whereDate('to_date', '>=', $today)->exists()) {
                        return 'On leave';
                    }
                    $status = AttendanceRecord::query()->where('employee_id', $record->id)->whereDate('date', $today)->value('status');

                    return $status ? config("humiq.attendance.statuses.{$status}", $status) : 'No punch yet';
                })->badge()->color(fn ($state) => match (true) {
                    str_contains($state, 'Present'), str_contains($state, 'home') => 'success', $state === 'On leave' => 'info', $state === 'Absent' => 'danger', default => 'gray'
                }),
            ])
            ->recordActions([
                Action::make('open')->label('Open')->url(fn (Employee $record) => EmployeeResource::getUrl('view', ['record' => $record]))->visible(fn () => auth()->user()->can('employee.view')),
                // HCM programme (row B): a promotion, transfer or manager change for a direct report, applied once HR approves.
                EmploymentChangeActions::request(),
            ]);
    }
}
