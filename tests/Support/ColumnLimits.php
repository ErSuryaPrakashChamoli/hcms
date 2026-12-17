<?php

namespace Tests\Support;

use Illuminate\Database\Events\QueryExecuted;
use RuntimeException;

/**
 * Production's database limits, enforced in the SQLite test database (2026-12-17).
 *
 * MariaDB in strict mode refuses a string longer than its column ("Data too long"), a number outside its column's range
 * ("Out of range value") and a TIMESTAMP outside 1970–2038. SQLite keeps none of these limits, so such a value passed
 * every test and failed only in production: a rule pack's source (found by the staging rehearsal of 2026-12-16) and a
 * learning certificate's number (2026-12-17). This listener checks every insert and update the tests run against the
 * limits in tests/Fixtures/column-limits.json (exported from MariaDB by tools/column-limits/export.py) and fails the
 * query the way MariaDB would.
 *
 * HUMIQ_COLUMN_LIMITS=report:<file> records each breach as a JSON line instead of failing; =off disables the check.
 */
final class ColumnLimits
{
    /** @var array<string, array<string, array<string, mixed>>>|null */
    private static ?array $limits = null;

    public static string $currentTest = '';

    public static function check(QueryExecuted $query): void
    {
        $mode = (string) (getenv('HUMIQ_COLUMN_LIMITS') ?: 'fail');
        if ($mode === 'off' || $query->connection->getDriverName() !== 'sqlite') {
            return;
        }
        $sql = ltrim($query->sql);
        $head = strtolower(substr($sql, 0, 7));
        if ($head !== 'insert ' && $head !== 'update ') {
            return;
        }
        $assignments = $head === 'insert ' ? self::insertAssignments($sql, $query->bindings) : self::updateAssignments($sql, $query->bindings);
        if ($assignments === null) {
            return;
        }
        [$table, $pairs] = $assignments;
        $columns = self::limits()[$table] ?? null;
        if ($columns === null) {
            return;
        }
        foreach ($pairs as [$column, $value]) {
            if (isset($columns[$column]) && ($problem = self::breach($columns[$column], $value)) !== null) {
                $message = "Production's database would refuse this {$head}on {$table}.{$column}: {$problem}";
                if (str_starts_with($mode, 'report:')) {
                    file_put_contents(substr($mode, 7), json_encode(['test' => self::$currentTest, 'table' => $table, 'column' => $column,
                        'problem' => $problem]).PHP_EOL, FILE_APPEND | LOCK_EX);

                    continue;
                }
                throw new RuntimeException($message);
            }
        }
    }

    /** @return array{0: string, 1: list<array{0: string, 1: mixed}>}|null */
    private static function insertAssignments(string $sql, array $bindings): ?array
    {
        if (! preg_match('/^insert\s+(?:or\s+\w+\s+)?into\s+"([^"]+)"\s*\(([^)]*)\)\s*values\s*/i', $sql, $m)) {
            return null;
        }
        $columns = array_map(fn (string $c) => trim($c, ' "'), explode(',', $m[2]));
        $count = count($columns);
        // Every value is a placeholder in the inserts Laravel builds; skip a statement with literals or expressions.
        $values = substr($sql, strlen($m[0]));
        $values = preg_replace('/\s+on\s+conflict.*$/is', '', $values);
        if ($count === 0 || preg_replace('/[\s(),?]/', '', (string) $values) !== '' || count($bindings) % $count !== 0) {
            return null;
        }
        $pairs = [];
        foreach (array_chunk(array_values($bindings), $count) as $row) {
            foreach ($row as $i => $value) {
                $pairs[] = [$columns[$i], $value];
            }
        }

        return [$m[1], $pairs];
    }

    /** @return array{0: string, 1: list<array{0: string, 1: mixed}>}|null */
    private static function updateAssignments(string $sql, array $bindings): ?array
    {
        if (! preg_match('/^update\s+"([^"]+)"\s+set\s+(.*?)(?:\s+where\s+.*)?$/is', $sql, $m)) {
            return null;
        }
        $pairs = [];
        $index = 0;
        $bindings = array_values($bindings);
        foreach (preg_split('/,\s*(?="[^"]+"\s*=)/', $m[2]) as $assignment) {
            if (! preg_match('/^\s*"([^"]+)"\s*=\s*(.*)$/s', $assignment, $a)) {
                return null;
            }
            $placeholders = substr_count($a[2], '?');
            if (trim($a[2]) === '?' && array_key_exists($index, $bindings)) {
                $pairs[] = [$a[1], $bindings[$index]];
            }
            $index += $placeholders;
        }

        return [$m[1], $pairs];
    }

    private static function breach(array $limit, mixed $value): ?string
    {
        if ($value === null || $value instanceof \DateTimeInterface && $limit['type'] !== 'timestamp') {
            return null;
        }
        if (is_bool($value)) {
            $value = (int) $value;
        }

        return match ($limit['type']) {
            'string' => is_scalar($value) && mb_strlen((string) $value) > $limit['max']
                ? mb_strlen((string) $value)." characters, the column holds {$limit['max']}" : null,
            'text' => is_scalar($value) && strlen((string) $value) > $limit['bytes']
                ? strlen((string) $value)." bytes, the column holds {$limit['bytes']}" : null,
            'decimal' => self::decimalBreach($limit, $value),
            'integer' => self::integerBreach($limit, $value),
            'timestamp' => self::timestampBreach($value),
            default => null,
        };
    }

    private static function decimalBreach(array $limit, mixed $value): ?string
    {
        if (! is_numeric($value)) {
            return null;
        }
        $max = 10 ** ($limit['precision'] - $limit['scale']) - 10 ** -$limit['scale'];

        return abs(round((float) $value, $limit['scale'])) > $max + 1e-9
            ? "{$value} is outside decimal({$limit['precision']},{$limit['scale']})" : null;
    }

    private static function integerBreach(array $limit, mixed $value): ?string
    {
        if (! is_numeric($value) || (string) (int) $value !== (string) $value && ! is_int($value)) {
            return null;
        }
        $bits = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32][$limit['size']] ?? null;
        if ($bits === null) {
            return null;
        }
        [$low, $high] = $limit['unsigned'] ? [0, 2 ** $bits - 1] : [-(2 ** ($bits - 1)), 2 ** ($bits - 1) - 1];

        return (int) $value < $low || (int) $value > $high ? "{$value} is outside {$limit['size']}".($limit['unsigned'] ? ' unsigned' : '') : null;
    }

    private static function timestampBreach(mixed $value): ?string
    {
        $text = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : (is_string($value) ? $value : null);
        if ($text === null || ! preg_match('/^\d{4}-\d{2}-\d{2}/', $text)) {
            return null;
        }

        return $text < '1970-01-01 00:00:01' || $text > '2038-01-19 03:14:07' ? "{$text} is outside TIMESTAMP's range (1970–2038)" : null;
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    private static function limits(): array
    {
        return self::$limits ??= json_decode((string) file_get_contents(__DIR__.'/../Fixtures/column-limits.json'), true, flags: JSON_THROW_ON_ERROR);
    }
}
