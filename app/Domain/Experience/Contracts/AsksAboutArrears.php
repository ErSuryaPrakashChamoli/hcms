<?php

namespace App\Domain\Experience\Contracts;

use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;

/**
 * Owner, 2026-12-30 ("before taking it as arrear always ask"): an ApprovalSource whose approval may put back-dated pay into
 * effect. The approval card asks, and the answer goes with the decision.
 */
interface AsksAboutArrears
{
    /**
     * The closed months approving this item reaches, or null when nothing is to be asked.
     *
     * @return array{months: string, payout: string}|null
     */
    public function arrearsQuestion(ApprovalItem $item, User $user): ?array;

    /** The source with the person's answer (null = not answered). */
    public function withArrears(?bool $arrears): static;
}
