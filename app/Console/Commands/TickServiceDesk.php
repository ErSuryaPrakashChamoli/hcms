<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** Pre-Phase 12 entry point, kept for existing cron entries: runs `humiq:service-desk:process`. */
class TickServiceDesk extends Command
{
    protected $signature = 'humiq:servicedesk:tick {--tenant=}';

    protected $description = 'Deprecated alias of humiq:service-desk:process';

    public function handle(): int
    {
        return $this->call('humiq:service-desk:process', array_filter(['--tenant' => $this->option('tenant')]));
    }
}
