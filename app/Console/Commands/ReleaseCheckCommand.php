<?php

namespace App\Console\Commands;

use App\Support\Operations\ReleaseChecks;
use Illuminate\Console\Command;

/**
 * Closure (runbook review): the deployment runbook's prerequisites as one command. --stage=before ahead of maintenance
 * mode (backup taken, tools, keys, disks), --stage=after once deploy.sh is done (no pending migration, worker and
 * scheduler alive). Exits non-zero on any failed check.
 */
class ReleaseCheckCommand extends Command
{
    protected $signature = 'humiq:release:check {--stage=before : before or after the release}
        {--mail-to= : Send a test e-mail to this operations mailbox}
        {--snapshot= : Reference of a provider snapshot taken in place of humiq:backup}
        {--json : Print JSON}';

    protected $description = 'Check the deployment runbook prerequisites (before / after a release)';

    public function handle(ReleaseChecks $checks): int
    {
        $stage = (string) $this->option('stage');
        if (! in_array($stage, ['before', 'after'], true)) {
            $this->error('--stage is before or after.');

            return self::INVALID;
        }
        $results = $checks->run($stage, $this->option('mail-to') ?: null, $this->option('snapshot') ?: null);
        $failed = collect($results)->where('status', ReleaseChecks::FAIL)->count();

        if ($this->option('json')) {
            $this->line(json_encode(['stage' => $stage, 'checks' => $results, 'failed' => $failed], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->table(['Area', 'Check', 'Result', 'Detail'], array_map(fn (array $c) => [$c['area'], $c['check'], strtoupper($c['status']), $c['detail']], $results));
            $this->line($failed === 0 ? 'No failed check.' : "{$failed} failed check(s).");
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
