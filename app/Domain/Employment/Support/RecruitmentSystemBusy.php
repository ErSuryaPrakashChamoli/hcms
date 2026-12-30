<?php

namespace App\Domain\Employment\Support;

use RuntimeException;

/** RMS integration: the recruitment system could not send a document just now (429 or 5xx), so it is worth trying again. */
final class RecruitmentSystemBusy extends RuntimeException {}
