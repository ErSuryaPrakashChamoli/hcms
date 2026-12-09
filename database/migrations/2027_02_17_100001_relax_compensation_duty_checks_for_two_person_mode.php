<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner, 2026-12-07: a change of pay needs four people (the default) or, when the organisation chooses, two
 * (setting compensation.approval_people; one rule in Compensation\Support\CompensationDuties). The database checks
 * written in October still demanded four different people, so in two-person mode the second person's approval
 * failed with "CONSTRAINT comp_changes_sod_check failed" (approved_by = reviewed_by).
 *
 * A database check cannot read a tenant's setting, so it now holds only what is true in both modes: the preparer
 * (proposed_by on a change, prepared_by on a cycle) never reviews, approves, rejects, schedules or executes their own
 * change. Keeping the reviewer, approver and executor apart in four-person mode stays with the services
 * (CompensationChanges, CompensationCycles via CompensationDuties), which already enforce it and are tested.
 *
 * DROP CONSTRAINT works on MySQL 8.0.19+ and MariaDB alike (production runs MariaDB; DROP CHECK is MySQL only).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->enforcesChecks()) {
            return;
        }
        $this->replace('compensation_changes', 'comp_changes_sod_check', '(reviewed_by IS NULL OR reviewed_by <> proposed_by)'
            .' AND (approved_by IS NULL OR approved_by <> proposed_by)'
            .' AND (rejected_by IS NULL OR rejected_by <> proposed_by)'
            .' AND (scheduled_by IS NULL OR scheduled_by <> proposed_by)'
            .' AND (effected_by IS NULL OR effected_by <> proposed_by)');
        $this->replace('compensation_cycles', 'comp_cycles_sod_check', '(reviewed_by IS NULL OR reviewed_by <> prepared_by)'
            .' AND (approved_by IS NULL OR approved_by <> prepared_by)'
            .' AND (executed_by IS NULL OR executed_by <> prepared_by)');
    }

    /** Puts back the four-person checks; fails if two-person decisions have been saved since (they would break them). */
    public function down(): void
    {
        if (! $this->enforcesChecks()) {
            return;
        }
        $this->replace('compensation_changes', 'comp_changes_sod_check', '(reviewed_by IS NULL OR reviewed_by <> proposed_by)'
            .' AND (approved_by IS NULL OR (approved_by <> proposed_by AND (reviewed_by IS NULL OR approved_by <> reviewed_by)))'
            .' AND (rejected_by IS NULL OR rejected_by <> proposed_by)'
            .' AND (scheduled_by IS NULL OR (scheduled_by <> proposed_by AND (reviewed_by IS NULL OR scheduled_by <> reviewed_by) AND (approved_by IS NULL OR scheduled_by <> approved_by)))'
            .' AND (effected_by IS NULL OR (effected_by <> proposed_by AND (reviewed_by IS NULL OR effected_by <> reviewed_by) AND (approved_by IS NULL OR effected_by <> approved_by)))');
        $this->replace('compensation_cycles', 'comp_cycles_sod_check', '(reviewed_by IS NULL OR reviewed_by <> prepared_by)'
            .' AND (approved_by IS NULL OR (approved_by <> prepared_by AND (reviewed_by IS NULL OR approved_by <> reviewed_by)))'
            .' AND (executed_by IS NULL OR (executed_by <> prepared_by AND (reviewed_by IS NULL OR executed_by <> reviewed_by) AND (approved_by IS NULL OR executed_by <> approved_by)))');
    }

    /** SQLite tests rely on the services and model guards, as the original compensation migrations do. */
    private function enforcesChecks(): bool
    {
        return in_array(DB::getDriverName(), ['mysql', 'mariadb'], true);
    }

    private function replace(string $table, string $name, string $condition): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->exists();
        if ($exists) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}");
        }
        DB::statement("ALTER TABLE {$table} ADD CONSTRAINT {$name} CHECK ({$condition})");
    }
};
