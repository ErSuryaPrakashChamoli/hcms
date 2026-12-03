<?php

namespace App\Domain\Employment\Imports\Workbooks;

use App\Domain\Employment\Imports\EmployeeImport;
use App\Support\Observability\QueueHeartbeat;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * Master uploads: where the background check of a workbook stands, kept on the upload (options.check) so every
 * screen says it plainly instead of spinning: waiting for the background worker, reading the workbook, reading
 * worksheet n of m, checking worksheet n of m — with when it was uploaded and started, the time it has taken, the
 * time it should still take, and whether it is stuck (no worker has picked it up, or the worker stopped part-way).
 *
 * The state is progress, not a change to the upload: it is written quietly (no audit entry, no import event).
 * Each check carries a token; a check started again (here, or queued again) takes a new one, and an older attempt
 * that a worker runs later sees it was replaced and stops without touching anything.
 */
final class CheckProgress
{
    public const QUEUED = 'queued';

    public const READING = 'reading';

    public const STAGING = 'staging';

    public const CHECKING = 'checking';

    public const DONE = 'done';

    /** The stages in order, as the screen names them. */
    public const STAGES = [
        self::QUEUED => 'Picked up by the background worker',
        self::READING => 'Workbook opened',
        self::STAGING => 'Worksheets read',
        self::CHECKING => 'Rows checked',
        self::DONE => 'Ready to review',
    ];

    /** How much of the work each stage is (measured: reading the file is quick, staging rows and checking them is not). */
    private const WEIGHTS = [self::READING => 0.05, self::STAGING => 0.35, self::CHECKING => 0.60];

    /** Seconds without news after which a check that was picked up is taken as stopped (at least; see stopAfter()). */
    public const STOPPED_AFTER = 600;

    /** @var array<int, array{per_row: float, rows_per_kb: float}> per tenant, for one request */
    private static array $rates = [];

    /**
     * A fresh check: queued now, with a new token. How it runs: "queue" (a background worker), "here" (in the request
     * of the person who asked, when no worker took it) or "web" (by the web server right after the page answered, because
     * no worker is running). A check after names were matched (`reread` false) checks the rows again without reading
     * the workbook again.
     *
     * @return array<string, mixed>
     */
    public static function fresh(EmployeeImport $master, string $how = 'queue'): array
    {
        $previous = (array) ($master->options['check'] ?? []);

        return ['stage' => self::QUEUED, 'token' => Str::random(20), 'how' => $how, 'queued_at' => now()->toIso8601String(), 'attempt' => (int) ($previous['attempt'] ?? 0) + 1];
    }

    /** Record how far the check got, and that it is alive (quietly: progress is not a change to the upload). */
    public static function mark(EmployeeImport $master, array $changes): void
    {
        $options = (array) (EmployeeImport::query()->whereKey($master->getKey())->value('options') ?? []);
        $options['check'] = array_merge((array) ($options['check'] ?? []), $changes, ['beat_at' => now()->toIso8601String()]);
        $master->forceFill(['options' => $options])->saveQuietly();
    }

    /** The token of the check in progress, as stored now. */
    public static function token(EmployeeImport $master): ?string
    {
        $options = (array) (EmployeeImport::query()->whereKey($master->getKey())->value('options') ?? []);

        return $options['check']['token'] ?? null;
    }

    /**
     * Everything a screen shows about a check in progress (or the last one).
     *
     * @return array{
     *     stage: string, state: string, title: string, detail: string, percent: ?int, steps: list<array{key: string, label: string, state: string, at: ?string}>,
     *     uploaded_at: Carbon, started_at: ?Carbon, beat_at: ?Carbon, waited: int, elapsed: ?int, quiet: ?int, eta: ?int, eta_label: ?string,
     *     rows: int, sheets: int, worker: string, waiting_long: bool, stopped: bool, can_check_here: bool, how: string, again: bool, short: string
     * }
     */
    public static function view(EmployeeImport $master): array
    {
        $c = (array) ($master->options['check'] ?? []);
        $now = now(self::zone());
        $uploadedAt = self::time($c['queued_at'] ?? null) ?? $master->created_at?->copy()->setTimezone(self::zone()) ?? $now;
        $startedAt = self::time($c['started_at'] ?? null);
        $beatAt = self::time($c['beat_at'] ?? null);
        $finished = self::time($c['finished_at'] ?? null);
        $stage = $startedAt === null ? self::QUEUED : (string) ($c['stage'] ?? self::READING);
        if (! WorkbookImports::checking($master) && $stage !== self::QUEUED) {
            $stage = self::DONE;
        }
        $rows = (int) ($c['rows'] ?? 0);
        $sheets = (int) ($c['sheets'] ?? 0);
        $sheetNo = (int) ($c['sheet_no'] ?? 0);
        $sheet = $c['sheet'] ?? null;
        $again = ($c['reread'] ?? true) === false;
        $how = (string) ($c['how'] ?? 'queue');

        $waited = max(0, (int) $uploadedAt->diffInSeconds($startedAt ?? $now, true));
        $elapsed = $startedAt === null ? null : max(0, (int) $startedAt->diffInSeconds($finished ?? $now, true));
        $quiet = $beatAt === null ? null : max(0, (int) $beatAt->diffInSeconds($now, true));
        $fraction = self::fraction($stage, $c);
        $percent = match ($stage) {
            self::QUEUED => null,
            self::DONE => 100,
            default => min(99, (int) round(100 * $fraction)),
        };

        // The time it should still take: from its own pace once a fair part is done, else from earlier checks.
        $rate = self::rates((int) $master->tenant_id);
        $expectedRows = $rows > 0 ? $rows : (int) round(max(0, (int) $master->size_bytes / 1024) * $rate['rows_per_kb']);
        // Checking the rows again skips reading the workbook (about a third of a first check).
        $expected = (int) ceil(4 + $expectedRows * $rate['per_row'] * ($again ? 0.6 : 1));
        $eta = match (true) {
            $stage === self::DONE => 0,
            $stage === self::QUEUED => $expected,
            $fraction >= 0.15 && $elapsed >= 5 => (int) ceil($elapsed * (1 - $fraction) / max($fraction, 0.01)),
            default => max(3, $expected - (int) $elapsed),
        };

        $workerAlive = QueueHeartbeat::alive();
        $worker = match (true) {
            in_array($how, ['here', 'web'], true) => 'here',
            QueueHeartbeat::inline() => 'inline',
            $workerAlive => 'running',
            QueueHeartbeat::age() === null => 'unknown',
            default => 'silent',
        };
        $checking = WorkbookImports::checking($master);
        $waitingLong = $checking && $stage === self::QUEUED && $waited >= (int) config('humiq.imports.workbooks.waiting_alert_seconds', 60);
        $stopped = $checking && $stage !== self::QUEUED && $quiet !== null && $quiet >= self::stopAfter($c);
        $state = match (true) {
            ! $checking => 'done',
            $stopped => 'stopped',
            $waitingLong => 'waiting',
            default => 'running',
        };

        $checked = number_format(min($rows, (int) ($c['rows_checked'] ?? 0))).' of '.number_format($rows).' rows checked';
        [$title, $detail] = match (true) {
            $stage === self::QUEUED && $waitingLong && $how === 'web' => ['Not started yet', 'No background worker is running, and the web server has not started the check either. Nothing is lost: check it here now, or start the queue worker on the server.'],
            $stage === self::QUEUED && $waitingLong => ['Not started yet: waiting for the background worker', $worker === 'running'
                ? 'The background worker is busy with other work and has not reached this workbook yet. It starts on its own; nothing is lost while it waits.'
                : 'No background worker has picked this workbook up. Checks run on a worker on the server; while none is running, the check cannot start. Nothing is lost: it starts as soon as one runs, or check it here now.'],
            $stage === self::QUEUED && $how === 'web' => [$again ? 'Checking the rows again' : 'Starting the check', 'No background worker is running, so this server checks the workbook itself. It starts within a few seconds; you can wait here or leave the page.'],
            $stage === self::QUEUED => [$again ? 'Waiting to check the rows again' : 'Waiting for the background worker', 'The workbook is saved and queued. The check usually starts within a few seconds.'],
            $stage === self::READING => ['Opening the workbook', 'Reading the file and finding the worksheets with rows.'],
            $stage === self::STAGING => [$sheet ? "Reading worksheet {$sheetNo} of {$sheets}: {$sheet}" : 'Reading the worksheets', number_format($rows).' row'.($rows === 1 ? '' : 's').' found in '.$sheets.' worksheet'.($sheets === 1 ? '' : 's').'; each one is taken in, then checked.'],
            $stage === self::CHECKING && $again => [$sheet ? "Checking the rows again: worksheet {$sheetNo} of ".(int) ($c['check_sheets'] ?? $sheets).", {$sheet}" : 'Checking the rows again',
                $checked.' with the names you matched. The workbook is not read again, so this is quicker than the first check.'],
            $stage === self::CHECKING => [$sheet ? "Checking worksheet {$sheetNo} of ".(int) ($c['check_sheets'] ?? $sheets).": {$sheet}" : 'Checking the rows', $checked.', in the order the worksheets run.'],
            default => ['Check finished', ''],
        };
        if ($stopped) {
            $last = Str::lcfirst($title);
            $title = 'The check has stopped responding';
            $detail = 'Nothing has been heard from it for '.self::duration((int) $quiet)." (it was {$last}). The worker may have stopped or been restarted part-way. Check it again: it starts from the beginning, and nothing is written until you approve.";
        }

        return [
            'stage' => $stage, 'state' => $state, 'title' => $title, 'detail' => $detail, 'percent' => $percent,
            'steps' => self::steps($stage, $c, $uploadedAt, $startedAt, $again),
            'uploaded_at' => $uploadedAt, 'started_at' => $startedAt, 'beat_at' => $beatAt,
            'waited' => $waited, 'elapsed' => $elapsed, 'quiet' => $quiet, 'eta' => $eta, 'eta_label' => self::etaLabel($eta, $stage),
            'rows' => $rows, 'sheets' => $sheets, 'worker' => $worker, 'waiting_long' => $waitingLong, 'stopped' => $stopped,
            'can_check_here' => ($waitingLong || $stopped) && (int) $master->size_bytes <= 1024 * (int) config('humiq.imports.workbooks.check_here_max_kb', 2048),
            'how' => $how, 'again' => $again,
            'short' => self::short($stage, $state, $c, $waited, $eta, $worker, $again),
        ];
    }

    /**
     * The time zone times are shown in: the viewer's own (profile), else their organisation's, else the server's. Times
     * the person compares with their own clock ("uploaded at 12:24") must read as on that clock.
     */
    public static function zone(): string
    {
        $zone = (string) (auth()->user()?->getAttributes()['timezone'] ?? '');
        if ($zone === '') {
            $zone = (string) (app(TenantContext::class)->current()?->getAttributes()['timezone'] ?? '');
        }

        return $zone !== '' && in_array($zone, timezone_identifiers_list(), true) ? $zone : (string) config('app.timezone');
    }

    /** One line for lists (Recent uploads, previous master uploads). */
    public static function line(EmployeeImport $master): string
    {
        return self::view($master)['short'];
    }

    /** "45 s", "2 min 10 s", "1 h 5 min". */
    public static function duration(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return match (true) {
            $seconds < 60 => $seconds.' s',
            $seconds < 3600 => intdiv($seconds, 60).' min'.($seconds % 60 > 0 ? ' '.($seconds % 60).' s' : ''),
            default => intdiv($seconds, 3600).' h'.(intdiv($seconds % 3600, 60) > 0 ? ' '.intdiv($seconds % 3600, 60).' min' : ''),
        };
    }

    // ---- internals -------------------------------------------------------------------------------------------------

    /** How much of the check is done, 0..1. */
    private static function fraction(string $stage, array $c): float
    {
        $rows = max(1, (int) ($c['rows'] ?? 0));
        if (($c['reread'] ?? true) === false) {
            return match ($stage) {
                self::CHECKING => min(1, (int) ($c['rows_checked'] ?? 0) / $rows),
                self::DONE => 1.0,
                default => 0.0,
            };
        }
        $staged = self::WEIGHTS[self::READING] + self::WEIGHTS[self::STAGING] * min(1, (int) ($c['rows_staged'] ?? 0) / $rows);

        return match ($stage) {
            self::READING => 0.0,
            self::STAGING => $staged,
            self::CHECKING => self::WEIGHTS[self::READING] + self::WEIGHTS[self::STAGING] + self::WEIGHTS[self::CHECKING] * min(1, (int) ($c['rows_checked'] ?? 0) / $rows),
            self::DONE => 1.0,
            default => 0.0,
        };
    }

    /** Silence long enough to call the check stopped: ten minutes, or three times what its current worksheet should take. */
    private static function stopAfter(array $c): int
    {
        return max(self::STOPPED_AFTER, (int) (3 * (int) ($c['sheet_rows'] ?? 0) * 0.05));
    }

    /** @return list<array{key: string, label: string, state: string, at: ?string}> */
    private static function steps(string $stage, array $c, Carbon $uploadedAt, ?Carbon $startedAt, bool $again = false): array
    {
        // Checking the rows again: the workbook is not opened or read again.
        $order = array_values(array_diff(array_keys(self::STAGES), $again ? [self::READING, self::STAGING] : []));
        $current = array_search($stage, $order, true);
        $out = [['key' => 'uploaded', 'label' => $again ? 'Names matched' : 'Uploaded', 'state' => 'done', 'at' => $uploadedAt->format('H:i:s')]];
        $labels = $again ? [self::QUEUED => 'Picked up', self::CHECKING => 'Rows checked again'] + self::STAGES : self::STAGES;
        foreach ($order as $i => $key) {
            $at = match ($key) {
                self::QUEUED => $startedAt?->format('H:i:s'),
                self::DONE => self::time($c['finished_at'] ?? null)?->format('H:i:s'),
                default => null,
            };
            // A stage is done once a later one has begun; the queued stage is done the moment the check starts.
            $out[] = ['key' => $key, 'label' => $labels[$key], 'state' => $i < $current || $stage === self::DONE ? 'done' : ($i === $current ? 'current' : 'todo'), 'at' => $at];
        }

        return $out;
    }

    private static function short(string $stage, string $state, array $c, int $waited, ?int $eta, string $worker, bool $again = false): string
    {
        $sheets = (int) ($c['sheets'] ?? 0);
        $left = $eta !== null && $eta > 0 ? ' · '.self::etaLabel($eta, $stage) : '';

        return match (true) {
            $state === 'stopped' => 'Check stopped responding: open it to check again',
            $state === 'waiting' && $worker === 'running' => 'In the queue for '.self::duration($waited).', worker busy',
            $state === 'waiting' => 'Not started: no worker for '.self::duration($waited),
            $stage === self::QUEUED => 'Queued '.self::duration($waited).' ago, starting',
            $stage === self::READING => 'Opening the workbook'.$left,
            $stage === self::STAGING => 'Reading worksheet '.(int) ($c['sheet_no'] ?? 0).' of '.$sheets.$left,
            $stage === self::CHECKING && $again => 'Checking the rows again'.$left,
            $stage === self::CHECKING => 'Checking worksheet '.(int) ($c['sheet_no'] ?? 0).' of '.(int) ($c['check_sheets'] ?? $sheets).$left,
            default => '',
        };
    }

    private static function etaLabel(?int $eta, string $stage): ?string
    {
        if ($eta === null || $stage === self::DONE) {
            return null;
        }
        $label = match (true) {
            $eta < 15 => 'a few seconds',
            $eta < 60 => 'under a minute',
            $eta < 3600 => 'about '.(int) ceil($eta / 60).' min',
            default => 'about '.self::duration((int) (ceil($eta / 300) * 300)),
        };

        return $stage === self::QUEUED ? $label.' once started' : $label.' left';
    }

    /**
     * The pace of this organisation's earlier checks: seconds per row, and rows per KB of workbook (to guess the rows
     * before the file is read). Defaults until a few checks have finished.
     *
     * @return array{per_row: float, rows_per_kb: float}
     */
    private static function rates(int $tenantId): array
    {
        if (isset(self::$rates[$tenantId])) {
            return self::$rates[$tenantId];
        }
        $perRow = [];
        $perKb = [];
        try {
            $recent = EmployeeImport::query()->where('type', 'like', WorkbookCatalogue::TYPE_PREFIX.'%')->whereNull('parent_id')
                ->where('created_at', '>=', now()->subDays(90))->latest('id')->limit(30)->get(['id', 'options', 'size_bytes']);
            foreach ($recent as $import) {
                $c = (array) ($import->options['check'] ?? []);
                $rows = (int) ($c['rows'] ?? 0);
                $seconds = (int) ($c['seconds'] ?? 0);
                // Only first checks (read and checked): a check of names only is quicker and would skew the pace.
                if ($rows > 0 && $seconds > 0 && ! isset($c['failed']) && ($c['reread'] ?? true) !== false) {
                    $perRow[] = $seconds / $rows;
                    if ((int) $import->size_bytes > 0) {
                        $perKb[] = $rows / max(1, (int) $import->size_bytes / 1024);
                    }
                }
            }
        } catch (Throwable) {
            // Only an estimate: the defaults do.
        }
        $median = function (array $values, float $default): float {
            if (count($values) < 2) {
                return $default;
            }
            sort($values);

            return (float) $values[intdiv(count($values), 2)];
        };

        return self::$rates[$tenantId] = [
            'per_row' => $median($perRow, (float) config('humiq.imports.workbooks.check_seconds_per_row', 0.05)),
            'rows_per_kb' => $median($perKb, 4.0),
        ];
    }

    private static function time(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }
        try {
            return Carbon::parse($value)->setTimezone(self::zone());
        } catch (Throwable) {
            return null;
        }
    }

    /** Test helper: forget the paces read in this process. */
    public static function flush(): void
    {
        self::$rates = [];
    }
}
