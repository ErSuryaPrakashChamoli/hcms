<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Experience\Services\MyRequests;
use App\Domain\Identity\Services\CurrentEmployee;
use Closure;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;

/**
 * HROne parity RQ-1 (matrix 20 §20.1.1 #7 "View pending request", §20.1.8 #10, §20.1.18 Leave / On duty #11): inside a
 * request form of the time-office family (leave, attendance regularisation, on duty, short leave, restricted holiday,
 * shift and week-off changes, overtime, comp-off), the person's own requests of the form's kind still waiting for a
 * decision — read from the request registry. Shown only when the form is for the signed-in person (never on an on-behalf
 * form); collapsed, read only, nothing in it is submitted.
 *
 * 2026-12-02: each form names its kind (Fix my attendance listed pending leave under "Requests of this kind").
 */
final class PendingRequestsPanel
{
    public const LIMIT = 10;

    /** The time-office kinds a form of the family can raise besides leave and attendance corrections. */
    private const OTHERS = ['leave', 'attendance_regularisation'];

    /**
     * @param  Closure(): ?Employee  $employee  the employee the form is for
     * @param  list<string>|Closure(Get): list<string>  $types  the request types the form raises (registry keys); none = the
     *                                                          time-office requests other than leave and attendance corrections
     * @param  string  $what  those requests in words, e.g. "leave requests"
     */
    public static function make(Closure $employee, array|Closure $types, string $what): Section
    {
        return Section::make('Your open requests')
            ->description("Your {$what} still waiting for a decision.")
            ->collapsible()->collapsed()
            ->visible(fn () => self::isOwn($employee()))
            ->schema([Text::make(fn (Get $get) => self::render(is_array($types) ? $types : $types($get)))]);
    }

    /** Whether the form is for the signed-in person's own employee record. */
    public static function isOwn(?Employee $employee): bool
    {
        $own = app(CurrentEmployee::class)->of(auth()->user());

        return $employee !== null && $employee->exists && $own !== null && (int) $own->getKey() === (int) $employee->getKey();
    }

    /** @param  list<string>  $types  registry keys; none = the time-office requests other than leave and attendance corrections */
    public static function render(array $types): HtmlString
    {
        $rows = app(MyRequests::class)->pending(auth()->user(), only: $types, except: $types === [] ? self::OTHERS : [], perType: self::LIMIT, family: 'time_office')->take(self::LIMIT);
        if ($rows->isEmpty()) {
            return new HtmlString('<p class="pos-body-sm pos-muted">No open requests.</p>');
        }
        $items = $rows->map(fn (array $row) => '<li class="pos-body-sm">'.e(implode(' · ', array_filter([
            $row['title'], $row['status_label'], $row['detail'],
        ]))).'</li>')->implode('');

        return new HtmlString('<ul class="space-y-2">'.$items.'</ul>');
    }
}
