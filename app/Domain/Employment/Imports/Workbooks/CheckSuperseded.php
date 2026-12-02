<?php

namespace App\Domain\Employment\Imports\Workbooks;

use Exception;

/**
 * A workbook check that a newer one replaced (checked again here, or queued again after it stopped): the older attempt
 * stops at its next step and leaves everything to the newer one. Not a RuntimeException, so nothing reads it as the
 * workbook's own problem.
 */
final class CheckSuperseded extends Exception {}
