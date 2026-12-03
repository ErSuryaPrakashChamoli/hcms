<?php

namespace App\Domain\Employment\Imports\Workbooks;

use App\Domain\Employment\Imports\EmployeeImportRow;

/**
 * The columns the error workbook puts before a worksheet's own (owner, 2026-12-03): each error of a row in a column of its
 * own, named after what it is about ("Error: Department"), so the same kind of error is always in the same column and one
 * filter lists everyone who has it. A row's second error about the same thing goes in "Error: Department (2)"; an error
 * that names no column goes in "Error: Other". A corrected error workbook is uploaded as it is: positions() finds these
 * columns so they are not read as data.
 */
final class ErrorColumns
{
    public const STATUS = 'Row status';

    /** Why a row without errors is listed (it waits for an earlier worksheet). */
    public const NOTE = 'Row note';

    public const PREFIX = 'Error: ';

    public const OTHER = 'Other';

    /** @var list<string> longest first, so "Employee code" wins over "Employee" */
    private readonly array $byLength;

    /** @var array<string, int> subject => the most errors one row has about it */
    private array $most = [];

    private bool $notes = false;

    /** @param  list<string>  $labels  the worksheet's column labels, in order */
    public function __construct(private readonly array $labels)
    {
        $byLength = array_values(array_unique(array_filter($labels, fn (string $l) => $l !== '')));
        usort($byLength, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        $this->byLength = $byLength;
    }

    /** Take in a row the workbook will list, so its columns exist. */
    public function add(EmployeeImportRow $row): void
    {
        foreach ($this->bySubject($row) as $subject => $errors) {
            $this->most[$subject] = max($this->most[$subject] ?? 0, count($errors));
        }
        $this->notes = $this->notes || self::note($row) !== '';
    }

    /** @return list<string> the headers, in the order of the worksheet's own columns */
    public function headers(): array
    {
        $headers = [];
        foreach ($this->subjects() as $subject) {
            for ($n = 1; $n <= $this->most[$subject]; $n++) {
                $headers[] = self::PREFIX.$subject.($n === 1 ? '' : " ({$n})");
            }
        }

        return $this->notes ? [...$headers, self::NOTE] : $headers;
    }

    /** @return list<string> the row's cells under headers() */
    public function cells(EmployeeImportRow $row): array
    {
        $errors = $this->bySubject($row);
        $cells = [];
        foreach ($this->subjects() as $subject) {
            array_push($cells, ...array_pad($errors[$subject] ?? [], $this->most[$subject], ''));
        }

        return $this->notes ? [...$cells, self::note($row)] : $cells;
    }

    /**
     * Where the helper columns are in a worksheet's header row (also those of the error workbooks made before 2026-12-03:
     * Sheet row, Status, What to fix — Status only directly before What to fix, as it is a real column elsewhere).
     *
     * @param  list<string>  $headers
     * @return list<int>
     */
    public static function positions(array $headers): array
    {
        $out = [];
        foreach ($headers as $i => $header) {
            if (in_array($header, [WorkbookImports::ROW_COLUMN, self::STATUS, self::NOTE, 'What to fix'], true) || str_starts_with($header, self::PREFIX)
                || ($header === 'Status' && ($headers[$i + 1] ?? null) === 'What to fix')) {
                $out[] = $i;
            }
        }

        return $out;
    }

    /** What an error is about: the column whose label it starts with, else Other. */
    private function subject(string $error): string
    {
        $error = trim($error);
        foreach ($this->byLength as $label) {
            if (mb_strtolower(mb_substr($error, 0, mb_strlen($label))) === mb_strtolower($label)
                && preg_match('/^[\p{L}\p{N}]/u', mb_substr($error, mb_strlen($label))) !== 1) {
                return $label;
            }
        }

        return self::OTHER;
    }

    /** @return array<string, list<string>> subject => the row's errors about it */
    private function bySubject(EmployeeImportRow $row): array
    {
        $errors = (array) ($row->errors ?? []);
        if ($errors === [] && $row->status === 'failed') {
            $errors = [(string) $row->result];
        }
        $out = [];
        foreach ($errors as $error) {
            if (trim((string) $error) !== '') {
                $out[$this->subject((string) $error)][] = (string) $error;
            }
        }

        return $out;
    }

    private static function note(EmployeeImportRow $row): string
    {
        return (array) ($row->errors ?? []) !== [] || $row->status === 'failed' ? '' : WorkbookImports::rowProblem($row);
    }

    /** @return list<string> the subjects with errors, in the order of the columns, Other last */
    private function subjects(): array
    {
        return array_values(array_filter([...array_unique($this->labels), self::OTHER], fn (string $s) => isset($this->most[$s])));
    }
}
