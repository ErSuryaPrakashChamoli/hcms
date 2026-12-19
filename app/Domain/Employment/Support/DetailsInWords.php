<?php

namespace App\Domain\Employment\Support;

use App\Domain\Attendance\Models\Shift;
use App\Domain\Configuration\Services\OptionLists;
use App\Support\Geography\Countries;
use Illuminate\Support\Carbon;

/**
 * A joiner's details as HR reads them: field => value becomes label => words (codes by their name, dates and yes/no written
 * out, what is empty left out). Used for what a recruitment system sent (RecruitmentDetails) and for what HumIQ has recorded
 * (JoinerRecord), so the two read the same.
 */
final class DetailsInWords
{
    private const LABELS = ['pan' => 'PAN', 'aadhaar_reference' => 'Aadhaar', 'uan' => 'UAN', 'pf_number' => 'PF number', 'esic_number' => 'ESIC number',
        'is_fresher' => 'Fresher', 'is_dependent' => 'Dependent', 'is_highest' => 'Highest qualification', 'state_code' => 'State', 'country_code' => 'Country',
        'board_or_university' => 'Board or university', 'grade_or_score' => 'Grade or score', 'personal_email' => 'Personal e-mail', 'email' => 'E-mail', 'from_date' => 'From', 'to_date' => 'To'];

    /** Codes are shown by their name: field => [option list or config key, whether it is an option list]. */
    private const OPTIONS = ['salutation' => ['salutations', true], 'relation' => ['family_relations', true], 'mode' => ['qualification_modes', true],
        'gender' => ['humiq.people.genders', false], 'marital_status' => ['humiq.people.marital_statuses', false], 'type' => ['humiq.people.address_types', false], 'state_code' => ['humiq.compliance.states', false]];

    /** @var array<string, array<string, string>> */
    private array $options = [];

    public function __construct(private readonly OptionLists $lists) {}

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $order  the fields to show, in order
     * @return array<string, string>
     */
    public function of(array $values, array $order): array
    {
        $rows = [];
        foreach ($order as $field) {
            $value = $values[$field] ?? null;
            if ($value === null || $value === '') {
                continue;
            }
            $rows[self::label($field)] = match (true) {
                is_bool($value) => $value ? 'Yes' : 'No',
                $value instanceof \DateTimeInterface => $value->format('d M Y'),
                $field === 'country_code' => Countries::all()[$value] ?? (string) $value,
                isset(self::OPTIONS[$field]) => $this->option($field, (string) $value),
                preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1 => Carbon::parse((string) $value)->format('d M Y'),
                default => (string) $value,
            };
        }

        return $rows;
    }

    public static function label(string $field): string
    {
        return self::LABELS[$field] ?? ucfirst(str_replace('_', ' ', $field));
    }

    /** The shift with its hours; a name that already gives them ("General (09:00–18:00)") is left as it is. */
    public static function shift(Shift $shift): string
    {
        [$from, $to] = [substr((string) $shift->start_time, 0, 5), substr((string) $shift->end_time, 0, 5)];

        return $shift->name.($from === '' || $to === '' || str_contains((string) $shift->name, $from) ? '' : " ({$from}–{$to})");
    }

    private function option(string $field, string $code): string
    {
        [$key, $list] = self::OPTIONS[$field];

        return (string) (($this->options[$field] ??= $list ? $this->lists->labels($key) : (array) config($key, []))[$code] ?? $code);
    }
}
