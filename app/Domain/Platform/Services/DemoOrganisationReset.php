<?php

namespace App\Domain\Platform\Services;

use App\Domain\Audit\Services\AuditAnchors;
use App\Domain\Offboarding\Services\ExportPackager;
use App\Domain\Offboarding\Services\LegalHolds;
use App\Domain\Offboarding\Support\DataInventory;
use App\Domain\Offboarding\Support\SchemaGraph;
use App\Domain\Platform\Enums\TenantStatus;
use App\Domain\Platform\Models\Tenant;
use App\Domain\Platform\Support\DemoOrganisation;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The nightly reset of the demo organisation (humiq:demo:reset): everything inside its tenant is deleted, then the demo
 * seeders build it again in the same tenant, so what visitors changed during the day is gone by morning and every shared
 * sign-in works again with the demo password.
 *
 * It uses what the tenant-deletion machinery knows about the schema (DataInventory, SchemaGraph, ExportPackager::rowsOf),
 * not its workflow: the demo is fictional, so there is no retention, export or second approval to wait for. The safety
 * rules stay:
 * - only the tenant at the demo address that a demo seeder marked as fictional, never a closed or deleted one, and never
 *   while a legal hold covers it;
 * - Markedge's own records and the exit's evidence (the categories a tenant deletion retains) are kept, and so is the
 *   tenant row (its id, status, plan, and everything the platform holds about it);
 * - nothing is deleted while a kept record (another tenant's, the platform's, a retained one) references a row the reset
 *   would delete: the reset stops and says which;
 * - the rows go in one transaction, children first with constraint checks on (the references that close a cycle cleared
 *   first), so a failure deletes nothing; the audit chain goes as a whole, under its chain lock; files go only once the
 *   rows are gone.
 */
final class DemoOrganisationReset
{
    public function __construct(
        private readonly LegalHolds $holds,
        private readonly TenantContext $tenants,
    ) {}

    /** Why the tenant cannot be reset, or null when it can. */
    public function refusal(?Tenant $tenant): ?string
    {
        if ($tenant === null) {
            return 'There is no demo organisation on this server.';
        }
        if ($tenant->slug !== DemoOrganisation::SLUG || ! DemoOrganisation::isMarked($tenant)) {
            return 'The tenant at the demo address was not created by the demo seeders: it is never reset.';
        }
        if (in_array($tenant->status, [TenantStatus::Closed, TenantStatus::Deleted], true)) {
            return "The demo organisation is {$tenant->status->value}: it is not reset.";
        }
        $held = array_values(array_unique(array_merge([], ...array_map(fn (string $category) => $this->holds->covering($tenant->getKey(), $category), $this->categories()))));

        return $held === [] ? null : 'A legal hold covers the demo organisation ('.implode(', ', $held).'): it is not reset.';
    }

    /**
     * Deletes everything inside the demo organisation's tenant (see the class doc).
     *
     * @return array{rows: int, tables: int, files: int}
     */
    public function purge(Tenant $tenant): array
    {
        $tenant = $this->tenants->bypass(fn () => Tenant::query()->findOrFail($tenant->getKey()));
        if (($why = $this->refusal($tenant)) !== null) {
            throw new RuntimeException($why);
        }
        [$children, $tables] = $this->tables();
        SchemaGraph::flush();
        $kept = $this->keptReferences($tenant, [...$children, ...$tables, 'audit_event_changes']);
        if ($kept !== []) {
            throw new RuntimeException('Kept records still reference the demo organisation, so nothing was reset: '.implode('; ', $kept));
        }
        $files = $this->referencedFiles($tenant);

        $rows = DB::transaction(function () use ($tenant, $children, $tables): int {
            $rows = 0;
            foreach ($children as $child) {
                $rows += ExportPackager::rowsOf($tenant, $child)->delete();
            }
            foreach (SchemaGraph::nullify($tables) as $ref) {
                ExportPackager::rowsOf($tenant, $ref['child'])->whereNotNull($ref['column'])->update([$ref['column'] => null]);
            }
            foreach (SchemaGraph::deletionOrder($tables) as $table) {
                $rows += $table === 'audit_events' ? $this->deleteAuditChain($tenant) : ExportPackager::rowsOf($tenant, $table)->delete();
            }
            foreach ([...$children, ...$tables] as $table) {
                if (ExportPackager::rowsOf($tenant, $table)->exists()) {
                    throw new RuntimeException("The demo organisation still has rows in {$table} after the reset: nothing was reset.");
                }
            }

            return $rows;
        });

        $this->forgetCaches($tenant);

        return ['rows' => $rows, 'tables' => count($children) + count($tables), 'files' => $this->deleteFiles($tenant, $files)];
    }

    /**
     * What the platform remembers of the tenant outside its rows: its settings and feature switches are cached for an hour
     * (and memoised in this process), so the rebuilt demo would otherwise keep a visitor's choices. Called after the rows
     * go and again once the demo is built (the seeders write settings directly).
     */
    public function forgetCaches(Tenant $tenant): void
    {
        app(SettingsRepository::class)->forget($tenant->getKey());
        SettingsRepository::flushMemo();
        app(FeatureFlags::class)->forget($tenant->getKey());
    }

    /** @return list<string> the categories a reset empties: every one a tenant deletion does not retain */
    private function categories(): array
    {
        return array_values(array_filter(DataInventory::categories(), fn (string $category) => DataInventory::CATEGORIES[$category]['action'] !== DataInventory::RETAIN));
    }

    /**
     * @return array{0: list<string>, 1: list<string>} the child tables (no tenant_id; deleted first) and the tenant tables,
     *                                                 the audit chain among them as audit_events (its changes go with it)
     */
    private function tables(): array
    {
        $children = [];
        $tables = [];
        foreach ($this->categories() as $category) {
            if ($category === 'audit') {
                $tables[] = 'audit_events';

                continue;
            }
            array_push($children, ...DataInventory::childrenOf($category));
            array_push($tables, ...DataInventory::TABLES[$category]);
        }

        $exists = fn (string $table): bool => Schema::hasTable($table);

        return [array_values(array_filter($children, $exists)), array_values(array_filter($tables, $exists))];
    }

    /**
     * Every reference to a row the reset would delete from a row it keeps: a kept table, or another tenant's (or the
     * platform's: tenant_id null) row of a table it empties for the demo only.
     *
     * @param  list<string>  $emptied
     * @return list<string>
     */
    private function keptReferences(Tenant $tenant, array $emptied): array
    {
        $set = array_flip($emptied);
        $found = [];
        foreach (SchemaGraph::edges() as $edge) {
            if (! isset($set[$edge['parent']]) || $edge['parent'] === 'tenants' || isset(DataInventory::CHILDREN[$edge['child']])) {
                continue;
            }
            $query = DB::table($edge['child'])->whereIn($edge['column'], ExportPackager::rowsOf($tenant, $edge['parent'])->select($edge['parent_column']));
            if (isset($set[$edge['child']])) {
                if (! Schema::hasColumn($edge['child'], 'tenant_id')) {
                    continue;
                }
                $query->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', '!=', $tenant->getKey()));
            }
            if ($query->exists()) {
                $found[] = "{$edge['child']}.{$edge['column']} → {$edge['parent']}";
            }
        }

        return $found;
    }

    /** The tenant's audit chain as a whole, under its chain lock (the one other sanctioned delete of audit rows). */
    private function deleteAuditChain(Tenant $tenant): int
    {
        DB::table('audit_chain_locks')->where('chain', 'tenant:'.$tenant->getKey())->lockForUpdate()->exists();
        $events = DB::table('audit_events')->where('tenant_id', $tenant->getKey());
        // HCM programme S6: the chain starts over, so its earlier anchors no longer apply (written once the reset commits).
        DB::afterCommit(fn () => app(AuditAnchors::class)->reset((int) $tenant->getKey(), 'demo organisation reset'));

        return DB::table('audit_event_changes')->whereIn('audit_event_id', (clone $events)->select('id'))->delete() + $events->delete();
    }

    /** @return list<array{disk: string, path: string}> every file a row of the demo points to (read before the rows go) */
    private function referencedFiles(Tenant $tenant): array
    {
        $files = [];
        foreach (DataInventory::FILES as $table => $columns) {
            if (! in_array(DataInventory::categoryOf($table), $this->categories(), true) || ! Schema::hasTable($table)) {
                continue;
            }
            $select = array_values(array_unique(array_merge(array_column($columns, 'path'), array_filter(array_column($columns, 'disk_column')))));
            foreach (ExportPackager::rowsOf($tenant, $table)->get($select) as $row) {
                foreach ($columns as $column) {
                    $path = (string) ($row->{$column['path']} ?? '');
                    if ($path !== '') {
                        $files[] = ['disk' => isset($column['disk_column']) ? (string) ($row->{$column['disk_column']} ?: DataInventory::disk('documents')) : DataInventory::disk($column['disk']), 'path' => $path];
                    }
                }
            }
        }

        return $files;
    }

    /**
     * The files the deleted rows pointed to, then everything under the demo's own folders.
     *
     * @param  list<array{disk: string, path: string}>  $files
     */
    private function deleteFiles(Tenant $tenant, array $files): int
    {
        $deleted = 0;
        foreach ($files as $file) {
            if (Storage::disk($file['disk'])->exists($file['path']) && Storage::disk($file['disk'])->delete($file['path'])) {
                $deleted++;
            }
        }
        foreach ($this->categories() as $category) {
            foreach (DataInventory::prefixes($tenant)[$category] ?? [] as $prefix) {
                $stored = Storage::disk($prefix['disk'])->allFiles($prefix['prefix']);
                if ($stored !== [] && Storage::disk($prefix['disk'])->delete($stored)) {
                    $deleted += count($stored);
                }
                Storage::disk($prefix['disk'])->deleteDirectory($prefix['prefix']);
            }
        }

        return $deleted;
    }
}
