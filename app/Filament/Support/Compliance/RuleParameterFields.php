<?php

namespace App\Filament\Support\Compliance;

use App\Domain\Compliance\Support\RuleParameters;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;

/**
 * Owner, 2026-11-29: a statutory rule version's parameters as a normal form — rates as percentages, rupee amounts,
 * month tick-boxes, slab tables — filled with the version's own values (RuleParameters says what each one is). fill()
 * turns a payload into the form's state, schema() draws the fields and payload() turns the state back into a payload of
 * the same shape and types, keeping a value exactly as it was when it was not changed.
 */
final class RuleParameterFields
{
    /** @return list<Component|Field> */
    public static function schema(string $code, array $payload, string $prefix = '', ?array $root = null): array
    {
        $root ??= $payload;
        $fields = [];
        foreach (RuleParameters::ordered($code, $payload) as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $spec = RuleParameters::spec($code, $path, $value);
            $name = self::stateKey($key);
            $help = $spec['help'];
            $fields[] = match ($spec['kind']) {
                'rate' => TextInput::make($name)->label($spec['label'])->numeric()->suffix('%')->minValue(0)->maxValue(100)->step('any')->helperText($help),
                'money' => TextInput::make($name)->label($spec['label'])->numeric()->prefix(RuleParameters::currency())->minValue(0)->step('any')->helperText($help)
                    ->placeholder($value === null ? RuleParameters::describe($code, $path, null) : null),
                'number' => TextInput::make($name)->label($spec['label'])->numeric()->minValue(0)->step('any')->helperText($help),
                'months' => CheckboxList::make($name)->label($spec['label'])->options(RuleParameters::MONTHS)->columns(4)->required()->bulkToggleable()->helperText($help)->columnSpanFull(),
                'periods' => Repeater::make($name)->label($spec['label'])->helperText($help)->columnSpanFull()
                    ->table([TableColumn::make('First month'), TableColumn::make('Last month')])
                    ->schema([Select::make('from')->options(RuleParameters::MONTHS)->required(), Select::make('to')->options(RuleParameters::MONTHS)->required()])
                    ->addActionLabel('Add a period')->reorderable(false)->minItems(1),
                'slabs' => self::slabs($code, $path, $name, (array) $value, $root, $spec),
                'choice' => Select::make($name)->label($spec['label'])->options($spec['options'] + (is_string($value) && ! array_key_exists($value, $spec['options']) ? [$value => $value] : []))
                    ->required()->selectablePlaceholder(false)->helperText($help),
                'bool' => Toggle::make($name)->label($spec['label'])->helperText($help),
                'classes' => CheckboxList::make($name)->label($spec['label'])->options(self::classifications((array) $value))->columns(3)->required()->helperText($help)->columnSpanFull(),
                'tags' => TagsInput::make($name)->label($spec['label'])->helperText($help)->columnSpanFull(),
                'group', 'month_groups' => Fieldset::make($spec['label'])->statePath($name)->schema(self::schema($code, (array) $value, $path, $root))->columns(2)->columnSpanFull(),
                default => TextInput::make($name)->label($spec['label'])->helperText($help)->columnSpanFull(),
            };
        }

        return $fields;
    }

    /** The form state for a payload. */
    public static function fill(string $code, array $payload, string $prefix = '', ?array $root = null): array
    {
        $root ??= $payload;
        $state = [];
        foreach ($payload as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $spec = RuleParameters::spec($code, $path, $value);
            $state[self::stateKey($key)] = match ($spec['kind']) {
                'rate' => is_numeric($value) ? self::toPercent((float) $value) : null,
                'months' => array_map('strval', (array) $value),
                'periods' => array_map(fn ($p) => ['from' => (string) ($p[0] ?? ''), 'to' => (string) ($p[1] ?? '')], (array) $value),
                'slabs' => self::slabState($code, $path, (array) $value, $root),
                'classes', 'tags' => array_values(array_map('strval', (array) $value)),
                'group', 'month_groups' => self::fill($code, (array) $value, $path, $root),
                default => $value,
            };
        }

        return $state;
    }

    /**
     * The payload from the form state, in the shape and types of the template (the version it starts from).
     */
    public static function payload(string $code, array $state, array $template, string $prefix = '', ?array $root = null): array
    {
        $root ??= $template;
        $out = [];
        foreach ($template as $key => $was) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            $spec = RuleParameters::spec($code, $path, $was);
            $value = $state[self::stateKey($key)] ?? null;
            $out[$key] = match ($spec['kind']) {
                'rate' => self::fromPercent($value, $was),
                'money', 'number' => self::number($value, $was),
                'months' => self::months($value, $was),
                'periods' => array_values(array_map(fn ($p) => [(int) ($p['from'] ?? 0), (int) ($p['to'] ?? 0)], array_values((array) $value))),
                'slabs' => self::slabPayload($code, $path, (array) $value, (array) $was, $root),
                'choice', 'text' => is_string($value) ? trim($value) : $value,
                'bool' => (bool) $value,
                'classes', 'tags' => array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), (array) $value), 'strlen'))),
                'group', 'month_groups' => self::payload($code, (array) $value, (array) $was, $path, $root),
                default => $value,
            };
        }

        return $out;
    }

    private static function slabs(string $code, string $path, string $name, array $rows, array $root, array $spec): Repeater
    {
        $width = max(array_map(fn ($r) => count((array) $r), $rows ?: [[0, 0]]));
        $columns = RuleParameters::columns($code, $path, $root, $width);

        return Repeater::make($name)->label($spec['label'])->helperText($spec['help'])->columnSpanFull()
            ->table(array_map(fn (array $c) => TableColumn::make($c[0]), $columns))
            ->schema(array_map(fn (array $c, int $i) => TextInput::make('c'.$i)->hiddenLabel()->numeric()->step('any')->minValue(0)
                ->required($c[1] !== 'money_upper')
                ->placeholder($c[1] === 'money_upper' ? 'and above' : null)
                ->suffix($c[1] === 'rate' ? '%' : null), $columns, array_keys($columns)))
            ->addActionLabel('Add a row')->minItems(1);
    }

    private static function slabState(string $code, string $path, array $rows, array $root): array
    {
        $width = max(array_map(fn ($r) => count((array) $r), $rows ?: [[0, 0]]));
        $columns = RuleParameters::columns($code, $path, $root, $width);

        return array_map(function ($row) use ($columns) {
            $out = [];
            foreach ($columns as $i => [$label, $kind]) {
                $cell = array_values((array) $row)[$i] ?? null;
                $out['c'.$i] = $kind === 'rate' && is_numeric($cell) ? self::toPercent((float) $cell) : $cell;
            }

            return $out;
        }, $rows);
    }

    private static function slabPayload(string $code, string $path, array $rows, array $was, array $root): array
    {
        $width = max(array_map(fn ($r) => count((array) $r), $was ?: [[0, 0]]));
        $columns = RuleParameters::columns($code, $path, $root, $width);
        $out = [];
        foreach (array_values($rows) as $r => $row) {
            $before = array_values((array) ($was[$r] ?? []));
            $line = [];
            foreach ($columns as $i => [$label, $kind]) {
                $cell = $row['c'.$i] ?? null;
                $line[] = $kind === 'rate' ? self::fromPercent($cell, $before[$i] ?? null) : self::number($cell, $before[$i] ?? null);
            }
            $out[] = $line;
        }

        return $out;
    }

    /** Earning classifications for the Labour Code wage heads, with any the version names already. */
    private static function classifications(array $current): array
    {
        $all = (array) config('peopleos.payroll.classifications');
        $earning = ['basic', 'da', 'retaining', 'hra', 'allowance', 'bonus', 'incentive', 'reimbursement', 'ex_gratia', 'other'];
        $options = array_intersect_key($all, array_flip($earning));
        foreach ($current as $c) {
            $options[$c] ??= (string) ($all[$c] ?? $c);
        }

        return $options;
    }

    private static function stateKey(int|string $key): string
    {
        return is_int($key) || ctype_digit((string) $key) ? 'k'.$key : (string) $key;
    }

    private static function toPercent(float $fraction): float
    {
        return round($fraction * 100, 8);
    }

    private static function fromPercent(mixed $value, mixed $was): int|float|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }
        $fraction = (float) $value / 100;

        // Not changed: keep the version's own value exactly (15/26/12 for gratuity, not a rounded percentage).
        return is_numeric($was) && abs((float) $was - $fraction) < 1e-9 ? $was + 0 : round($fraction, 10);
    }

    private static function number(mixed $value, mixed $was): int|float|string|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_numeric($value)) {
            return (string) $value;
        }
        $number = (float) $value;
        if (is_numeric($was) && abs((float) $was - $number) < 1e-9) {
            return $was + 0;
        }

        return floor($number) == $number && abs($number) < PHP_INT_MAX ? (int) $number : $number;
    }

    private static function months(mixed $value, mixed $was): array
    {
        $months = array_values(array_unique(array_map('intval', array_filter((array) $value, fn ($m) => is_numeric($m)))));
        sort($months);
        $before = array_map('intval', (array) $was);
        $sorted = $before;
        sort($sorted);

        // The same months: keep the version's own order (the half-year each deduction month belongs to).
        return $sorted === $months ? $before : $months;
    }
}
