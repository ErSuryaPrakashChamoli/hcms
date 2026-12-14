<?php

use Illuminate\Support\Facades\File;

/*
 * HCM programme (operations): `humiq:backup` takes a gzip dump with its SHA-256, reads it back, keeps only its own dumps
 * within the retention, and refuses what it cannot back up. MySQL / MariaDB use mysqldump (checked on a private server,
 * see docs/go-live/HUMIQ_TEST_REPORT.md); here a SQLite file stands in.
 */

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/humiq-backup-test-'.uniqid();
    File::ensureDirectoryExists($this->dir.'/out');
    $this->db = $this->dir.'/probe.sqlite';
    $pdo = new PDO('sqlite:'.$this->db);
    $pdo->exec('create table people (id integer primary key, name text)');
    $pdo->exec("insert into people (name) values ('Asha'), ('Ravi')");
    config([
        'database.connections.backup_probe' => ['driver' => 'sqlite', 'database' => $this->db, 'prefix' => ''],
        'database.connections.backup_memory' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        'database.connections.backup_pgsql' => ['driver' => 'pgsql', 'database' => 'x'],
        'humiq.backup.path' => $this->dir.'/out',
    ]);
});

afterEach(fn () => File::deleteDirectory($this->dir));

it('takes a dump with its checksum and manifest line, and verifies it', function () {
    $this->artisan('humiq:backup', ['--connection' => 'backup_probe', '--keep' => 35])->assertSuccessful();

    $dumps = glob($this->dir.'/out/db-backup_probe-*.sqlite.gz');
    expect($dumps)->toHaveCount(1)
        ->and(File::exists($dumps[0].'.sha256'))->toBeTrue()
        ->and(gzdecode(File::get($dumps[0])))->toBe(File::get($this->db))
        ->and(json_decode(trim(File::get($this->dir.'/out/manifest.jsonl')), true))->toMatchArray(['connection' => 'backup_probe', 'driver' => 'sqlite', 'sha256' => hash_file('sha256', $dumps[0])])
        ->and(decoct(fileperms($dumps[0]) & 0777))->toBe('600');

    $this->artisan('humiq:backup', ['--verify' => $dumps[0]])->assertSuccessful();
    File::append($dumps[0], 'x');
    $this->artisan('humiq:backup', ['--verify' => $dumps[0]])->assertFailed();
});

it('prunes only its own dumps older than the retention', function () {
    $old = $this->dir.'/out/db-backup_probe-20260101-010000.sqlite.gz';
    File::put($old, gzencode('old'));
    File::put($old.'.sha256', 'x');
    File::put($this->dir.'/out/notes.txt', 'keep me');
    touch($old, now()->subDays(40)->getTimestamp());
    touch($this->dir.'/out/notes.txt', now()->subDays(400)->getTimestamp());

    $this->artisan('humiq:backup', ['--connection' => 'backup_probe', '--keep' => 35])->assertSuccessful();

    expect(File::exists($old))->toBeFalse()->and(File::exists($old.'.sha256'))->toBeFalse()
        ->and(File::exists($this->dir.'/out/notes.txt'))->toBeTrue()
        ->and(glob($this->dir.'/out/db-backup_probe-*.sqlite.gz'))->toHaveCount(1);
});

it('refuses a database it cannot back up, leaving nothing behind', function () {
    $this->artisan('humiq:backup', ['--connection' => 'backup_memory'])->assertFailed();
    $this->artisan('humiq:backup', ['--connection' => 'backup_pgsql'])->assertFailed();

    expect(glob($this->dir.'/out/db-*'))->toBe([]);
});
