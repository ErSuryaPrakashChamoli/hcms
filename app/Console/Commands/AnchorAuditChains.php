<?php

namespace App\Console\Commands;

use App\Domain\Audit\Services\AuditAnchors;
use Illuminate\Console\Command;

/** HCM programme M6: writes each audit chain's head outside the database (scheduled daily, after the verification). */
class AnchorAuditChains extends Command
{
    protected $signature = 'humiq:audit:anchor';

    protected $description = 'Write the head of every audit chain outside the database, for the verifier to compare';

    public function handle(AuditAnchors $anchors): int
    {
        $this->info($anchors->write().' audit chains anchored.');

        return self::SUCCESS;
    }
}
