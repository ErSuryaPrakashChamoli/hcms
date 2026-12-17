<?php

/*
 * The tests enforce production's column limits (tests/Support/ColumnLimits.php, 2026-12-17). These tests prove the
 * check refuses what MariaDB refuses, lets through what fits, and that its limits file (tests/Fixtures/column-limits.json)
 * knows every string and decimal column the migrations create, so a new migration cannot slip past it.
 * tests/MySql/ColumnLimitsFixtureTest.php compares the file with a migrated MariaDB / MySQL schema, limit by limit.
 */

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ColumnLimits;

function columnLimitsCheck(string $sql, array $bindings): void
{
    ColumnLimits::check(new QueryExecuted($sql, $bindings, 0.1, DB::connection()));
}

it('fails a query that writes a string longer than its column, as MariaDB does', function () {
    $tenant = provisionTenant();

    expect(fn () => DB::table('tenants')->where('id', $tenant->id)->update(['country_code' => 'IND']))
        ->toThrow(RuntimeException::class, "Production's database would refuse this update on tenants.country_code: 3 characters, the column holds 2");
});

it('refuses strings, decimals, integers and TIMESTAMPs that production would refuse', function () {
    expect(fn () => columnLimitsCheck('insert into "learning_certificates" ("number", "status") values (?, ?)', [str_repeat('N', 101), 'issued']))
        ->toThrow(RuntimeException::class, 'learning_certificates.number: 101 characters, the column holds 100')
        ->and(fn () => columnLimitsCheck('update "learning_certificates" set "score" = ? where "id" = ?', [1000, 1]))
        ->toThrow(RuntimeException::class, '1000 is outside decimal(5,2)')
        ->and(fn () => columnLimitsCheck('update "learning_certificates" set "is_external" = ? where "id" = ?', [300, 1]))
        ->toThrow(RuntimeException::class, '300 is outside tinyint')
        ->and(fn () => columnLimitsCheck('update "tenants" set "session_epoch" = ? where "id" = ?', [-1, 1]))
        ->toThrow(RuntimeException::class, '-1 is outside int unsigned')
        ->and(fn () => columnLimitsCheck('update "learning_certificates" set "revoked_at" = ? where "id" = ?', ['2099-12-31 00:00:00', 1]))
        ->toThrow(RuntimeException::class, "2099-12-31 00:00:00 is outside TIMESTAMP's range");
});

it('lets through values that fit, in bulk inserts and upserts too, and reads every row of a bulk insert', function () {
    columnLimitsCheck('insert into "learning_certificates" ("number", "score") values (?, ?), (?, ?)', [str_repeat('N', 100), 999.99, 'B', 0]);
    columnLimitsCheck('insert into "learning_certificates" ("number") values (?) on conflict ("number") do update set "score" = "excluded"."score"', ['A']);
    columnLimitsCheck('update "learning_certificates" set "score" = "score" + ?, "number" = ? where "id" = ?', [5000, 'A', 1]);
    columnLimitsCheck('update "learning_certificates" set "revoked_at" = ? where "id" = ?', ['2038-01-19 03:14:07', 1]);

    expect(fn () => columnLimitsCheck('insert into "learning_certificates" ("number", "score") values (?, ?), (?, ?)', ['A', 1, 'B', 1000]))
        ->toThrow(RuntimeException::class, 'learning_certificates.score');
});

it('knows every string and decimal column the migrations create', function () {
    $limits = json_decode((string) file_get_contents(base_path('tests/Fixtures/column-limits.json')), true);
    $missing = [];
    foreach (Schema::getTables() as $table) {
        if (str_starts_with($table['name'], 'sqlite_')) {
            continue;
        }
        foreach (Schema::getColumns($table['name']) as $column) {
            $type = strtolower((string) $column['type_name']);
            $expected = match (true) {
                in_array($type, ['varchar', 'char'], true) => 'string',
                $type === 'numeric' => 'decimal',
                default => null,
            };
            if ($expected !== null && ($limits[$table['name']][$column['name']]['type'] ?? null) !== $expected) {
                $missing[] = "{$table['name']}.{$column['name']} ({$type})";
            }
        }
    }

    // A failure here means a migration changed the schema: regenerate the file with tools/column-limits/export.py.
    expect($missing)->toBe([]);
});
