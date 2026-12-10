<?php

namespace App\Domain\Experience\Contracts;

use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;
use Carbon\CarbonInterface;

/**
 * Owner, 2026-12-10: an ApprovalSource whose items are not registered requests (a pay review cycle …) may still tell the
 * approver their trail — whom it waits with and every step so far — in the same panel as a request's (RequestTimeline).
 */
interface TellsItsTrail
{
    /** @return array{entries: list<array<string, mixed>>, pending: bool, waiting: list<string>, due: ?CarbonInterface, via: ?string}|null */
    public function trail(ApprovalItem $item, User $viewer): ?array;
}
