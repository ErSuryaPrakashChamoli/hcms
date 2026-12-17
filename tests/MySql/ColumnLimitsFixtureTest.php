<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
| The feature tests hold every insert and update to production's column limits (tests/Support/ColumnLimits.php), read
| from tests/Fixtures/column-limits.json. This test migrates a real MariaDB / MySQL database from scratch and compares
| its information_schema with that file, limit by limit, so the file cannot drift from the migrations. Off unless
| pointed at a disposable database whose name contains "workbook" (HUMIQ_MYSQL_WORKBOOK_DB), like WorkbookMySqlTest.
*/

beforeEach(function () {
    $database = (string) env('HUMIQ_MYSQL_WORKBOOK_DB', '');
    if ($database === '' || ! str_contains($database, 'workbook')) {
        $this->markTestSkipped('Set HUMIQ_MYSQL_WORKBOOK_DB to a disposable MySQL database (name containing "workbook").');
    }
    config(['database.connections.workbook' => array_merge(config('database.connections.mysql'), ['database' => $database]), 'database.default' => 'workbook']);
    DB::purge('workbook');
    if (! ($GLOBALS['humiq_workbook_migrated'] ?? false)) {
        Artisan::call('migrate:fresh', ['--database' => 'workbook', '--force' => true]);
        $GLOBALS['humiq_workbook_migrated'] = true;
    }
    $this->database = $database;
});

it('matches the column limits file with the migrated schema, column by column', function () {
    $exporter = base_path('tools/column-limits/export.py');
    $query = trim(Process::run(['python3', '-I', $exporter, '--query', $this->database])->throw()->output());
    $rows = collect(DB::connection('workbook')->select($query))
        ->map(fn (object $row) => implode("\t", array_map(fn ($v) => (string) $v, array_values((array) $row))))
        ->implode("\n");
    $written = tempnam(sys_get_temp_dir(), 'limits');
    Process::input($rows)->run(['python3', '-I', $exporter, '--write', $written])->throw();

    $live = json_decode((string) file_get_contents($written), true);
    $fixture = json_decode((string) file_get_contents(base_path('tests/Fixtures/column-limits.json')), true);
    unlink($written);

    $differences = [];
    foreach (array_unique([...array_keys($live), ...array_keys($fixture)]) as $table) {
        foreach (array_unique([...array_keys($live[$table] ?? []), ...array_keys($fixture[$table] ?? [])]) as $column) {
            if (($live[$table][$column] ?? null) != ($fixture[$table][$column] ?? null)) {
                $differences[] = "{$table}.{$column}: database ".json_encode($live[$table][$column] ?? null).', file '.json_encode($fixture[$table][$column] ?? null);
            }
        }
    }

    // A difference means a migration changed a column: regenerate the file with tools/column-limits/export.py.
    expect(count($live))->toBeGreaterThan(500)
        ->and($differences)->toBe([]);
});
