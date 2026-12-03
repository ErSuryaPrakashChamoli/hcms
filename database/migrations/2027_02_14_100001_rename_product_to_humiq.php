<?php

use App\Domain\Compliance\Models\ComplianceRuleNotice;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The product was renamed from PeopleOS to HumIQ (2026-11-30). A database made before the rename gets the new names:
 * three columns, one stored status, the in-app notifications (their key and text), permission descriptions, the public
 * website's copy (every revision, so restoring an old one cannot bring the old name back), and the product's own
 * wording in compliance evidence: verification notes, requirement excerpts and a regulatory notice, whose checksum is
 * recomputed so the pack sync still finds it. A fresh database already has the new names.
 *
 * Left as they were: audit events (hash-chained), the log of e-mails and messages already sent, and anything an
 * organisation wrote itself.
 */
return new class extends Migration
{
    private const COLUMNS = [
        ['parallel_payroll_lines', 'peopleos_value', 'humiq_value'],
        ['integration_mappings', 'peopleos_type', 'humiq_type'],
        ['integration_mappings', 'peopleos_id', 'humiq_id'],
    ];

    private const NAME = ['PeopleOS' => 'HumIQ', 'PEOPLEOS' => 'HUMIQ'];

    public function up(): void
    {
        $this->renameColumns(from: 1, to: 2);
        DB::table('parallel_payroll_lines')->where('status', 'missing_peopleos')->update(['status' => 'missing_humiq']);
        $this->renameStored(['"peopleos":' => '"humiq":'] + self::NAME, self::NAME);
        $this->renameNotices(toNew: true);
    }

    public function down(): void
    {
        $this->renameColumns(from: 2, to: 1);
        DB::table('parallel_payroll_lines')->where('status', 'missing_humiq')->update(['status' => 'missing_peopleos']);
        $back = array_flip(self::NAME);
        $this->renameStored(['"humiq":' => '"peopleos":'] + $back, $back);
        $this->renameNotices(toNew: false);
    }

    private function renameColumns(int $from, int $to): void
    {
        foreach (self::COLUMNS as $column) {
            if (Schema::hasColumn($column[0], $column[$from]) && ! Schema::hasColumn($column[0], $column[$to])) {
                Schema::table($column[0], fn ($table) => $table->renameColumn($column[$from], $column[$to]));
            }
        }
    }

    /**
     * @param  array<string, string>  $notifications  replacements in the in-app notifications (key, then text)
     * @param  array<string, string>  $name  replacements of the name elsewhere
     */
    private function renameStored(array $notifications, array $name): void
    {
        $this->renameInText('notifications', 'data', $notifications);
        $this->renameInText('permissions', 'description', $name);
        $this->renameInText('website_revisions', 'content', $name + [strtolower(array_key_first($name)) => strtolower(reset($name))]);
        foreach (['notes', 'mapping', 'requirement_text'] as $column) {
            $this->renameInText('compliance_rule_verifications', $column, $name);
        }
        foreach (['requirement_excerpt', 'note'] as $column) {
            $this->renameInText('compliance_rule_parameters', $column, $name);
        }
    }

    /** @param  array<string, string>  $pairs */
    private function renameInText(string $table, string $column, array $pairs): void
    {
        if (! Schema::hasColumn($table, $column)) {
            return;
        }
        $query = DB::table($table)->where(function ($q) use ($column, $pairs) {
            foreach (array_keys($pairs) as $old) {
                $q->orWhere($column, 'like', '%'.$old.'%');
            }
        });
        $query->orderBy('id')->chunkById(50, function ($rows) use ($table, $column, $pairs) {
            foreach ($rows as $row) {
                DB::table($table)->where('id', $row->id)->update([$column => strtr((string) $row->{$column}, $pairs)]);
            }
        });
    }

    /**
     * A notice is found by the checksum of its pack definition, so its text and checksum change together: each pack
     * notice is matched under its wording before the rename and moved to its wording now (or back).
     */
    private function renameNotices(bool $toNew): void
    {
        if (! Schema::hasTable('compliance_rule_notices')) {
            return;
        }
        foreach (glob(database_path('data/compliance/notices/*.php')) ?: [] as $file) {
            foreach (require $file as $now) {
                $before = $now;
                foreach (['title', 'summary'] as $field) {
                    $before[$field] = strtr((string) $now[$field], array_flip(self::NAME));
                }
                [$from, $to] = $toNew ? [$before, $now] : [$now, $before];
                if ($from === $to) {
                    continue;
                }
                DB::table('compliance_rule_notices')->where('checksum', ComplianceRuleNotice::checksumFor($from))
                    ->update(['title' => $to['title'], 'summary' => $to['summary'], 'checksum' => ComplianceRuleNotice::checksumFor($to)]);
            }
        }
    }
};
