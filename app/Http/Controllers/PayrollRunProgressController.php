<?php

namespace App\Http\Controllers;

use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollRunProgress;
use Illuminate\Http\JsonResponse;

/** How far the calculation of a run has come, asked by Run payroll while it waits for the result. */
class PayrollRunProgressController extends Controller
{
    public function __invoke(int $run, PayrollRunProgress $progress): JsonResponse
    {
        $found = PayrollRun::query()->findOrFail($run);
        abort_unless(auth()->user()?->can('view', $found) ?? false, 403);
        $state = $progress->of($found);

        return response()->json(['running' => $state !== null] + ($state ?? ['done' => 0, 'total' => 0, 'net' => 0.0]))->header('Cache-Control', 'no-store');
    }
}
