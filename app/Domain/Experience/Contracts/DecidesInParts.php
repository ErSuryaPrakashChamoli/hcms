<?php

namespace App\Domain\Experience\Contracts;

use App\Domain\Experience\Support\ApprovalItem;
use App\Domain\Identity\Models\User;

/**
 * Owner, 2026-12-08 ("approve all except one"): an ApprovalSource whose items hold several parts — a pay review cycle's
 * employees — that the approver may decide one by one. Optional: an item of a source that does not implement it is
 * decided whole, as before.
 */
interface DecidesInParts
{
    /**
     * The parts the person may pick on this item, or [] when it is decided whole (one part only, or a step that
     * cannot leave anything out).
     *
     * @return list<array{id: int, label: string, detail: ?string}>
     */
    public function parts(ApprovalItem $item, User $user): array;

    /**
     * Decide the picked parts: "approve" approves them and rejects the others; "reject" rejects them and leaves the
     * others waiting. Picking every part is the same as deciding the item whole.
     *
     * @param  list<int>  $picked
     */
    public function decideParts(ApprovalItem $item, User $user, string $decision, array $picked, ?string $note): string;
}
