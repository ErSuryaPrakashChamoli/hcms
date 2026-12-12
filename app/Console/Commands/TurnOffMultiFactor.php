<?php

namespace App\Console\Commands;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\MultiFactor;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Owner, 2026-12-11: turn multi-factor authentication off for one person from the server (any account: workspace user,
 * platform operator, website team member), or back on with --on. Audited (source console, no actor).
 */
class TurnOffMultiFactor extends Command
{
    protected $signature = 'humiq:mfa:off {email} {--reason= : Why it is turned off (required unless --on)} {--on : Turn it back on instead}';

    protected $description = 'Turn multi-factor authentication off for one person (password only), or back on with --on (audited)';

    public function handle(MultiFactor $mfa): int
    {
        $user = User::query()->where('email', strtolower(trim((string) $this->argument('email'))))->first();
        if ($user === null) {
            $this->error('No account uses that address.');

            return self::FAILURE;
        }
        try {
            if ($this->option('on')) {
                $mfa->turnOn($user, null);
                $this->info('Multi-factor authentication is on again for '.$user->email.'. They set it up at their next sign-in if it is required.');

                return self::SUCCESS;
            }
            $mfa->turnOff($user, trim((string) $this->option('reason')), null);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info('Multi-factor authentication is off for '.$user->email.'. They sign in with their password only.');

        return self::SUCCESS;
    }
}
