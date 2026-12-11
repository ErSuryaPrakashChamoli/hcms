<?php

namespace App\Domain\Compensation\Support;

use App\Domain\Compensation\Models\SalaryStructure;
use App\Domain\Compensation\Models\SalaryStructureVersion;

/**
 * One salary structure that applies to an employee (StructureMatches): whether it names them, how specific its cover
 * is (two for each position dimension it is narrowed by, one for a single company) and why it applies, in words.
 */
final class StructureMatch
{
    public function __construct(
        public readonly SalaryStructure $structure,
        public readonly SalaryStructureVersion $version,
        public readonly bool $named,
        public readonly int $specificity,
        public readonly string $reason,
    ) {}

    public static function of(SalaryStructureVersion $version, int $employeeId): self
    {
        $named = $version->names($employeeId);
        $restrictions = $version->restrictions();
        $labels = array_map(fn (string $column) => strtolower(SalaryStructureVersion::dimensions()[$column]), array_keys($restrictions));
        $last = array_pop($labels);
        $reason = match (true) {
            $named => 'Named for this employee',
            $last !== null => 'For their '.($labels === [] ? $last : implode(', ', $labels).' and '.$last),
            $version->company_id !== null => 'For their company',
            default => 'For every company',
        };

        // Each position dimension outweighs the company: a structure for a department (any company) comes before one for
        // the whole company, and the same department in one company before it in every company.
        return new self($version->structure, $version, $named, 2 * count($restrictions) + ($version->company_id !== null ? 1 : 0), $reason);
    }
}
