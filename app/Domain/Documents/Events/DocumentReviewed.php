<?php

namespace App\Domain\Documents\Events;

use App\Domain\Documents\Models\EmployeeDocument;
use Illuminate\Foundation\Events\Dispatchable;

/** A document was verified or rejected by HR (Documents::review), after the change is saved. */
final class DocumentReviewed
{
    use Dispatchable;

    public function __construct(public readonly EmployeeDocument $document, public readonly bool $verified) {}
}
