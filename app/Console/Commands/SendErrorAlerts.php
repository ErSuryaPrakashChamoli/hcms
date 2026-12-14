<?php

namespace App\Console\Commands;

use App\Domain\Platform\Services\PlatformErrorAlerts;
use Illuminate\Console\Command;

/** Operability: every minute, alerts platform operators to new, spiking or recurring errors (PlatformErrorAlerts). */
class SendErrorAlerts extends Command
{
    protected $signature = 'humiq:errors:alert';

    protected $description = 'Alert platform operators to new, spiking or recurring errors (in-app, e-mail, optional webhook)';

    public function handle(PlatformErrorAlerts $alerts): int
    {
        $this->info($alerts->send().' error alert(s) sent');

        return self::SUCCESS;
    }
}
