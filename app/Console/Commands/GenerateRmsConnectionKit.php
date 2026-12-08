<?php

namespace App\Console\Commands;

use App\Domain\Integration\Support\RecruitmentConnectionKit;
use Illuminate\Console\Command;

/** RMS integration: the generic recruitment connection kit (docs/api/rms-connection-kit.md), from the implemented contract. */
class GenerateRmsConnectionKit extends Command
{
    protected $signature = 'humiq:rms-kit {--check : Fail when the committed docs/api/rms-connection-kit.md is out of date}';

    protected $description = 'Generate the recruitment-system connection kit (docs/api/rms-connection-kit.md) from the implemented contract';

    public const PATH = 'docs/api/rms-connection-kit.md';

    public function handle(): int
    {
        $kit = RecruitmentConnectionKit::markdown(host: 'https://{your-humiq-host}')."\n";
        $path = base_path(self::PATH);
        if ($this->option('check')) {
            if (! is_file($path) || file_get_contents($path) !== $kit) {
                $this->error(self::PATH.' is out of date; run php artisan humiq:rms-kit');

                return self::FAILURE;
            }
            $this->info(self::PATH.' is up to date.');

            return self::SUCCESS;
        }
        file_put_contents($path, $kit);
        $this->info('Wrote '.self::PATH.'.');

        return self::SUCCESS;
    }
}
