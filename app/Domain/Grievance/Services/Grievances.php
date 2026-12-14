<?php

namespace App\Domain\Grievance\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Configuration\Applicability\EntityApplicability;
use App\Domain\Employment\Models\Employee;
use App\Domain\Grievance\Models\Grievance;
use App\Domain\Grievance\Models\GrievanceCategory;
use App\Domain\Grievance\Models\GrievanceNote;
use App\Domain\Grievance\Models\GrievanceTransition;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Services\AccessScopes;
use App\Domain\ServiceDesk\Events\ServiceDeskEvent;
use App\Support\Numbering\NumberSequences;
use App\Support\Numbering\NumberSeries;
use App\Support\Storage\FileSafety;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Grievance handling (§49, extended in Phase 12). Confidential by design. A case is open to:
 * - its handlers (handles()): the assignee, explicitly granted users, holders of the category's handler roles, and, for
 *   non-confidential categories only (or confidential ones with no handler roles yet), grievance managers within
 *   their organisation scope;
 * - for non-anonymous cases, the employee who raised it.
 *
 * There is no blanket access: not for HR roles, not for platform administrators, not for managers,
 * mentors, buddies or project leads. Every read of a case is audited as sensitive access, and case
 * numbers come from a locked sequence.
 *
 * HCM programme K (2026-12-14): every status, handler, access and escalation change is appended to the case's history
 * (grievance_transitions: from, to, who, when, note), read through historyView(); the first handler action stamps the
 * first response (the first-response clock of GrievanceEscalations); handler actions with a named actor are checked
 * here, not only on screen.
 */
final class Grievances
{
    public function __construct(private readonly AuditRecorder $audit) {}

    public function raise(GrievanceCategory $category, ?Employee $employee, string $subject, string $details, string $severity = 'medium', bool $anonymous = false, ?User $raiser = null): Grievance
    {
        if ($anonymous && ! $category->allow_anonymous) {
            throw new RuntimeException('This category does not accept anonymous cases.');
        }
        if (! $anonymous && $employee === null) {
            throw new RuntimeException('A named grievance needs the employee.');
        }
        // Configuration applicability: a category limited to some companies is not used by another company's people.
        if ($employee !== null && ($company = NumberSeries::companyOf($employee)) !== null && ! app(EntityApplicability::class)->appliesTo($category, $company)) {
            throw new RuntimeException("The category {$category->name} is not used by this employee's company.");
        }
        app(NumberSequences::class)->ensure('GRV', NumberSequences::highest(Grievance::class));

        return DB::transaction(function () use ($category, $employee, $subject, $details, $severity, $anonymous, $raiser) {
            $assignee = $this->pickHandler($category);
            $grievance = new Grievance([
                'number' => app(NumberSequences::class)->next('GRV', NumberSequences::highest(Grievance::class)),
                'grievance_category_id' => $category->id,
                'employee_id' => $anonymous ? null : $employee?->id,
                'is_anonymous' => $anonymous,
                'subject' => $subject,
                'details' => $details,
                'severity' => $severity,
                'status' => $assignee ? 'under_review' : 'submitted',
                'assignee_id' => $assignee,
                'access_user_ids' => [],
                'due_on' => now()->addDays($category->sla_days)->startOfDay(),
                'first_response_due_at' => $category->first_response_hours ? now()->addHours($category->first_response_hours) : null,
            ]);
            if ($anonymous) {
                // The audit trail never names an anonymous complainant: the automatic entry (it would carry the signed-in
                // user) is skipped, and a fresh instance is returned so later changes are audited again.
                $grievance->withoutAuditing()->save();
                $grievance = Grievance::query()->withoutGlobalScope(AccessScope::class)->findOrFail($grievance->id);
            } else {
                $grievance->save();
            }
            $this->audit->record(AuditAction::Create, 'grievance', $grievance, [], null, actor: $anonymous ? null : $raiser, metadata: ['category' => $category->code, 'severity' => $severity, 'anonymous' => $anonymous], anonymous: $anonymous);

            $this->log($grievance, 'status', null, 'submitted', $anonymous ? null : $raiser, $anonymous ? 'anonymous' : 'user');
            if ($assignee) {
                $this->log($grievance, 'assignment', null, null, null, 'system', toUser: $assignee);
                $this->log($grievance, 'status', 'submitted', 'under_review', null, 'system');
            }
            ServiceDeskEvent::dispatch('grievance.raised', $grievance, ['number' => $grievance->number, 'category' => $category->name, 'severity' => $severity], array_filter([$grievance->assignee_id]));

            return $grievance;
        });
    }

    private function pickHandler(GrievanceCategory $category): ?int
    {
        $candidates = Role::query()->whereIn('id', $category->handler_role_ids ?? [])->get()->flatMap(fn (Role $r) => $r->users()->get())->unique('id')->filter(fn (User $u) => $u->isActive());
        if ($candidates->isEmpty()) {
            return null;
        }

        return $candidates->sortBy(fn (User $u) => Grievance::query()->where('assignee_id', $u->id)->whereIn('status', Grievance::OPEN)->count())->first()->id;
    }

    public function canAccess(User $user, Grievance $grievance): bool
    {
        return $this->handles($user, $grievance) || $this->isComplainant($user, $grievance);
    }

    /**
     * Whether the user works the case: the assignee, a user granted access, a holder of the category's handler roles, or
     * (non-confidential categories, or confidential ones with no handler roles yet) a grievance manager in scope. The
     * employee who raised it is not a handler.
     */
    public function handles(User $user, Grievance $grievance): bool
    {
        if ((int) $grievance->assignee_id === (int) $user->id || in_array($user->id, $grievance->access_user_ids ?? [], true)) {
            return true;
        }
        $category = $this->categoryOf($grievance);
        $handlerRoles = $category?->handler_role_ids ?? [];
        if ($handlerRoles !== [] && $user->roles()->whereIn('roles.id', $handlerRoles)->exists()) {
            return true;
        }

        // Grievance managers see non-confidential cases in their organisation scope, and confidential
        // ones only where no handler roles are configured yet (otherwise nobody could work the case).
        return $category && (! $category->is_confidential || $handlerRoles === []) && $user->hasPermission('grievance.manage') && $this->inScope($user, $grievance);
    }

    /** The named employee who raised the case (never for an anonymous case). */
    public function isComplainant(User $user, Grievance $grievance): bool
    {
        return ! $grievance->is_anonymous && $grievance->employee_id
            && Employee::query()->withoutGlobalScope(AccessScope::class)->where('user_id', $user->id)->where('id', $grievance->employee_id)->exists();
    }

    /** Anonymous cases have no employee to scope by; named cases follow the employee's organisation scope. */
    private function inScope(User $user, Grievance $grievance): bool
    {
        if ($grievance->employee_id === null) {
            return true;
        }
        $employee = Employee::query()->withoutGlobalScope(AccessScope::class)->find($grievance->employee_id);

        return $employee !== null && app(AccessScopes::class)->allows($user, $employee);
    }

    private function categoryOf(Grievance $grievance): ?GrievanceCategory
    {
        return $grievance->relationLoaded('category') ? $grievance->category : $grievance->category()->first();
    }

    /**
     * Phase 14: evidence moves from the upload area into the case's tenant folder
     * (`tenants/{tenant}/grievances/{case}/{ulid}.{ext}`). The file type and size are checked against the
     * document rules, and its SHA-256 is recorded and verified on every download. The case file never
     * points at an arbitrary path.
     *
     * @return array{attachment_path: string, attachment_name: string, attachment_sha256: string}
     */
    private function storeEvidence(Grievance $grievance, string $upload, ?string $name): array
    {
        $disk = Storage::disk(config('humiq.documents.disk', 'local'));
        $source = ltrim(str_replace(['\\', '..'], ['/', ''], $upload), '/');
        $directory = "tenants/{$grievance->tenant_id}/grievances/{$grievance->id}";
        if (! (str_starts_with($source, 'grievances/') || str_starts_with($source, $directory.'/')) || ! $disk->exists($source)) {
            throw new RuntimeException('The evidence upload was not found.');
        }
        $original = $name ?? basename($source);
        try {
            $extension = FileSafety::assertAllowed($original, (int) $disk->size($source), FileSafety::sniff((string) $disk->get($source)));
        } catch (RuntimeException $e) {
            $disk->delete($source);
            throw $e;
        }
        $path = $directory.'/'.Str::ulid().'.'.$extension;
        $disk->move($source, $path);

        return ['attachment_path' => $path, 'attachment_name' => Str::limit($original, 250, ''), 'attachment_sha256' => hash('sha256', (string) $disk->get($path))];
    }

    /** Temporary signed link to a case-file attachment; the route re-authorises the case and the note's visibility. */
    public function attachmentUrl(GrievanceNote $note, int $minutes = 15): ?string
    {
        return $note->attachment_path === null ? null
            : URL::temporarySignedRoute('grievances.attachment', now()->addMinutes($minutes), ['grievance' => $note->grievance_id, 'note' => $note->id]);
    }

    public function recordAccess(Grievance $grievance, User $user): void
    {
        $this->audit->record(AuditAction::View, 'grievance', $grievance, [], null, actor: $user, metadata: ['sensitive' => true, 'confidential' => (bool) $grievance->category()->value('is_confidential')]);
    }

    public function assign(Grievance $grievance, User $assignee, ?User $actor = null): Grievance
    {
        if (! $grievance->isOpen()) {
            throw new RuntimeException('The case is closed.');
        }
        $this->assertHandler($grievance, $actor);
        if (! $assignee->isActive() || (int) $assignee->tenant_id !== (int) $grievance->tenant_id || ! ($assignee->hasPermission('grievance.view') || $assignee->hasPermission('grievance.manage'))) {
            throw new RuntimeException('A case is assigned only to an active grievance handler.');
        }
        $before = $grievance->assignee_id;
        if ((int) $before === (int) $assignee->id) {
            throw new RuntimeException('The case is already assigned to '.$assignee->name.'.');
        }
        DB::transaction(function () use ($grievance, $assignee, $actor, $before) {
            $status = $grievance->status;
            $grievance->update(['assignee_id' => $assignee->id, 'status' => $status === 'submitted' ? 'under_review' : $status]);
            $this->audit->record(AuditAction::Delegated, 'grievance', $grievance, [['field' => 'assignee_id', 'before' => $before, 'after' => $assignee->id]], null, actor: $actor);
            $this->log($grievance, 'assignment', null, null, $actor, $actor ? 'user' : 'system', fromUser: $before, toUser: $assignee->id);
            if ($status !== $grievance->status) {
                $this->log($grievance, 'status', $status, $grievance->status, $actor, $actor ? 'user' : 'system');
            }
        });
        ServiceDeskEvent::dispatch('grievance.assigned', $grievance, ['number' => $grievance->number], [$assignee->id]);

        return $grievance;
    }

    public function grantAccess(Grievance $grievance, User $user, string $reason, ?User $actor = null): Grievance
    {
        // Phase 12: only someone working the case grants access, with a reason, to a grievance viewer.
        $actor ??= auth()->user();
        if ($actor === null || ! $this->canAccess($actor, $grievance) || ! ($actor->hasPermission('grievance.manage') || (int) $grievance->assignee_id === (int) $actor->id)) {
            throw new RuntimeException('Only the case handler or a grievance manager with access can grant access.');
        }
        if (blank($reason) || ! $user->isActive() || ! ($user->hasPermission('grievance.view') || $user->hasPermission('grievance.manage'))) {
            throw new RuntimeException('Access is granted, with a reason, only to an active grievance viewer.');
        }
        $ids = collect($grievance->access_user_ids ?? [])->push($user->id)->unique()->values()->all();
        DB::transaction(function () use ($grievance, $user, $reason, $actor, $ids) {
            $grievance->withAuditReason($reason)->update(['access_user_ids' => $ids]);
            $this->audit->record(AuditAction::PermissionChanged, 'grievance', $grievance, [['field' => 'access_user_ids', 'before' => null, 'after' => $user->email]], $reason, actor: $actor);
            $this->log($grievance, 'access', null, null, $actor, 'user', $reason, toUser: $user->id);
        });

        return $grievance;
    }

    public function addNote(Grievance $grievance, User $author, string $type, string $body, bool $visibleToEmployee = false, ?string $attachmentPath = null, ?string $attachmentName = null): GrievanceNote
    {
        if ($grievance->status === 'closed') {
            throw new RuntimeException('The case is closed.');
        }

        $evidence = $attachmentPath !== null ? $this->storeEvidence($grievance, $attachmentPath, $attachmentName) : ['attachment_path' => null, 'attachment_name' => null, 'attachment_sha256' => null];
        $note = DB::transaction(function () use ($grievance, $author, $type, $body, $visibleToEmployee, $evidence) {
            $note = GrievanceNote::create(['grievance_id' => $grievance->id, 'author_id' => $author->id, 'type' => $type, 'body' => $body, 'visible_to_employee' => $visibleToEmployee || $type === 'employee', ...$evidence]);
            $handler = $type !== 'employee' && $this->handles($author, $grievance);
            if ($type === 'action' && in_array($grievance->status, ['under_review', 'investigating'], true)) {
                $before = $grievance->status;
                $grievance->update(['status' => 'action_taken'] + $this->firstResponse($grievance, $handler));
                $this->log($grievance, 'status', $before, 'action_taken', $author, 'user', 'Action recorded on the case file');
            } elseif (($stamp = $this->firstResponse($grievance, $handler)) !== []) {
                $grievance->update($stamp);
            }

            return $note;
        });

        $employeeUser = $grievance->is_anonymous ? null : $grievance->employee()->value('user_id');
        $recipients = $type === 'employee' && $author->id === $employeeUser ? array_filter([$grievance->assignee_id]) : ($visibleToEmployee ? array_filter([$employeeUser]) : []);
        ServiceDeskEvent::dispatch('grievance.updated', $grievance, ['number' => $grievance->number, 'type' => $type], $recipients);

        return $note;
    }

    public function setStatus(Grievance $grievance, string $status, ?User $actor = null, ?string $note = null): Grievance
    {
        if (! array_key_exists($status, config('humiq.grievance.statuses'))) {
            throw new RuntimeException('Unknown status.');
        }
        if (! in_array($status, ['under_review', 'investigating', 'action_taken'], true)) {
            throw new RuntimeException($status === 'submitted' ? 'A case does not go back to submitted.' : 'Use resolve(), close() or withdraw().');
        }
        if (! $grievance->isOpen()) {
            throw new RuntimeException('The case is not open.');
        }
        $this->assertHandler($grievance, $actor);
        $before = $grievance->status;
        if ($before === $status) {
            throw new RuntimeException('The case is already '.strtolower((string) config("humiq.grievance.statuses.{$status}", $status)).'.');
        }
        DB::transaction(function () use ($grievance, $status, $actor, $note, $before) {
            $grievance->withAuditReason($note)->update(['status' => $status] + $this->firstResponse($grievance, $actor !== null));
            $this->audit->record(AuditAction::Update, 'grievance', $grievance, [['field' => 'status', 'before' => $before, 'after' => $status]], $note, actor: $actor);
            $this->log($grievance, 'status', $before, $status, $actor, $actor ? 'user' : 'system', $note);
        });

        return $grievance;
    }

    public function resolve(Grievance $grievance, string $resolution, ?User $actor = null): Grievance
    {
        if (! $grievance->isOpen()) {
            throw new RuntimeException('The case is not open.');
        }
        $this->assertHandler($grievance, $actor);
        $before = $grievance->status;
        DB::transaction(function () use ($grievance, $resolution, $actor, $before) {
            $grievance->update(['status' => 'resolved', 'resolution' => $resolution, 'resolved_at' => now()] + $this->firstResponse($grievance, $actor !== null));
            $this->audit->record(AuditAction::Approved, 'grievance', $grievance, [['field' => 'status', 'before' => $before, 'after' => 'resolved']], $resolution, actor: $actor);
            $this->log($grievance, 'status', $before, 'resolved', $actor, $actor ? 'user' : 'system');
        });
        ServiceDeskEvent::dispatch('grievance.resolved', $grievance, ['number' => $grievance->number], array_filter([$grievance->is_anonymous ? null : $grievance->employee()->value('user_id')]));

        return $grievance;
    }

    public function close(Grievance $grievance, ?User $actor = null): Grievance
    {
        if (! in_array($grievance->status, ['resolved', 'withdrawn'], true)) {
            throw new RuntimeException('Resolve the case before closing it.');
        }
        $this->assertHandler($grievance, $actor);
        $before = $grievance->status;
        DB::transaction(function () use ($grievance, $actor, $before) {
            $grievance->update(['status' => 'closed', 'closed_at' => now()]);
            $this->log($grievance, 'status', $before, 'closed', $actor, $actor ? 'user' : 'system');
        });

        return $grievance;
    }

    public function withdraw(Grievance $grievance, User $employeeUser, string $reason): Grievance
    {
        if ($grievance->is_anonymous || $grievance->employee()->value('user_id') !== $employeeUser->id) {
            throw new RuntimeException('Only the employee who raised the case can withdraw it.');
        }
        if (! $grievance->isOpen()) {
            throw new RuntimeException('The case is not open.');
        }
        $before = $grievance->status;
        DB::transaction(function () use ($grievance, $employeeUser, $reason, $before) {
            $grievance->withAuditReason($reason)->update(['status' => 'withdrawn', 'closed_at' => now()]);
            $this->log($grievance, 'status', $before, 'withdrawn', $employeeUser, 'user', $reason);
        });

        return $grievance;
    }

    /** Cases past due that are still open: escalate to grievance managers once a day. */
    public function overdue()
    {
        return Grievance::query()->with('category')->whereIn('status', Grievance::OPEN)->whereDate('due_on', '<', now())->get();
    }

    /**
     * What of the case history the user may read:
     * - `full` for the case's handlers (every change, who, the notes, who an escalation went to);
     * - `statuses` for the named employee who raised a non-confidential case (status changes and their times only);
     * - null for everyone else, and for the employee who raised a confidential case.
     */
    public function historyView(User $user, Grievance $grievance): ?string
    {
        if ($this->handles($user, $grievance)) {
            return 'full';
        }

        return ! $this->categoryOf($grievance)?->is_confidential && $this->isComplainant($user, $grievance) ? 'statuses' : null;
    }

    /**
     * The history query limited to what the user may read (nothing when they may read none of it).
     *
     * @template T of Builder|Relation
     *
     * @param  T  $query  on grievance_transitions
     * @return T
     */
    public function constrainHistory(Builder|Relation $query, User $user, Grievance $grievance): Builder|Relation
    {
        $view = $this->historyView($user, $grievance);

        return $query->where('grievance_transitions.grievance_id', $grievance->id)
            ->when($view === null, fn ($q) => $q->whereRaw('1 = 0'))
            ->when($view === 'statuses', fn ($q) => $q->where('kind', 'status'));
    }

    /** @return Collection<int, GrievanceTransition> the history rows the user may read, oldest first */
    public function history(User $user, Grievance $grievance): Collection
    {
        return $this->constrainHistory(GrievanceTransition::query(), $user, $grievance)->with(['actor', 'fromUser', 'toUser'])->orderBy('id')->get();
    }

    /** Refuses a named actor who is not working the case (a system run passes no actor). */
    private function assertHandler(Grievance $grievance, ?User $actor): void
    {
        if ($actor !== null && ! Gate::forUser($actor)->allows('update', $grievance)) {
            throw new RuntimeException('Only the case handler or a grievance manager with access can do this.');
        }
    }

    /** @return array<string, mixed> the first-response stamp, when this is the first handler action on the case */
    private function firstResponse(Grievance $grievance, bool $byHandler): array
    {
        return $byHandler && $grievance->first_responded_at === null ? ['first_responded_at' => now()] : [];
    }

    /** Appends one history row (never the complaint text: notes are the handler's own words or the reason given). */
    public function log(Grievance $grievance, string $kind, ?string $from, ?string $to, ?User $actor, string $via = 'user', ?string $note = null, ?int $fromUser = null, ?int $toUser = null, ?array $recipients = null): GrievanceTransition
    {
        return GrievanceTransition::query()->create([
            'grievance_id' => $grievance->id, 'kind' => $kind, 'from_value' => $from, 'to_value' => $to, 'from_user_id' => $fromUser, 'to_user_id' => $toUser,
            'actor_id' => $actor?->id, 'via' => $via, 'note' => $note === null || trim($note) === '' ? null : Str::limit(trim($note), 2000, ''),
            'recipient_user_ids' => $recipients, 'operation_id' => Context::get('audit.operation_id'),
        ]);
    }
}
