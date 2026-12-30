<?php

namespace App\Domain\Payroll\Services;

use App\Domain\Payroll\Models\PayrollRun;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * How far a calculation has come, for the person watching it (Run payroll). The calculation is one database transaction, so
 * its rows, and anything in the database cache, are invisible until it ends: the count is kept in the file cache instead.
 * It is only ever shown: nothing decides on it, and a lost entry means no more than no progress bar.
 */
final class PayrollRunProgress
{
    /** An interrupted calculation stops showing after this long. */
    private const SECONDS = 120;

    private float $written = 0.0;

    public function report(PayrollRun $run, int $done, int $total, float $net): void
    {
        $now = microtime(true);
        if ($done > 0 && $done < $total && $now - $this->written < 0.25) {
            return;
        }
        $this->written = $now;
        rescue(fn () => $this->store()->put($this->key($run), ['done' => $done, 'total' => $total, 'net' => round($net, 2)], self::SECONDS), report: false);
    }

    public function finish(PayrollRun $run): void
    {
        rescue(fn () => $this->store()->forget($this->key($run)), report: false);
    }

    /** @return array{done: int, total: int, net: float}|null null = nothing is being calculated */
    public function of(PayrollRun $run): ?array
    {
        return rescue(fn () => $this->store()->get($this->key($run)), null, false);
    }

    private function store(): Repository
    {
        return Cache::store('file');
    }

    private function key(PayrollRun $run): string
    {
        return "payroll-progress:{$run->tenant_id}:{$run->getKey()}";
    }
}
