<?php

namespace App\Filament\Support;

use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Services\JoiningDateCorrections;
use App\Filament\Support\Review\Outcome;
use App\Support\Money\IndianNumber;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Throwable;

/** Employee 360 → Action → Correct joining date: the date, then everything it changes (JoiningDateCorrections decides). */
final class JoiningDateActions
{
    public static function correct(): Action
    {
        return Action::make('correctJoiningDate')
            ->label('Correct joining date')
            ->icon(Heroicon::OutlinedCalendarDays)
            ->visible(fn (?Employee $record) => $record !== null && auth()->user() !== null && app(JoiningDateCorrections::class)->refusal(auth()->user(), $record) === null)
            ->modalHeading(fn (Employee $record) => 'Correct the joining date of '.$record->loadMissing('person')->display_name)
            ->modalSubmitActionLabel('Correct date')
            ->fillForm(fn (Employee $record) => ['joining_date' => $record->joining_date?->toDateString(), 'with_salary' => true])
            ->steps([
                Step::make('Date')->schema([
                    DatePicker::make('joining_date')->label('Joining date')->native(false)->required()->live()->maxDate(today())
                        ->rule(fn (Employee $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            $date = self::date($value);
                            $refusal = $date === null ? 'Choose a date.' : app(JoiningDateCorrections::class)->dateRefusal($record, $date);
                            if ($refusal !== null) {
                                $fail($refusal);
                            }
                        }),
                    Textarea::make('reason')->label('Reason')->required()->maxLength(500)->rows(3),
                ]),
                Step::make('Review')->schema([
                    Text::make(fn (Get $get, Employee $record) => self::review($get, $record))->columnSpanFull(),
                    Toggle::make('with_salary')->label('Send the same salary from the new date for approval')
                        ->visible(function (Get $get, Employee $record): bool {
                            $preview = self::preview($get, $record);

                            return $preview !== null && $preview['salary'] !== null && $preview['salary_refusal'] === null;
                        }),
                ]),
            ])
            ->action(fn (Employee $record, array $data) => ServiceDeskActions::run(
                fn () => app(JoiningDateCorrections::class)->correct($record, (string) $data['joining_date'], (string) $data['reason'], auth()->user(), (bool) ($data['with_salary'] ?? false)),
                function (array $result): string {
                    if ($result['salary_refusal'] !== null) {
                        Notification::make()->warning()->title('Salary not sent for approval')->body($result['salary_refusal'])->persistent()->send();
                    }

                    return 'Joining date corrected to '.$result['employee']->joining_date->format('d M Y').($result['salary'] !== null ? ' · salary sent for approval ('.$result['salary']->reference.')' : '');
                },
            ));
    }

    private static function date(mixed $value): ?Carbon
    {
        try {
            return blank($value) ? null : Carbon::parse((string) $value)->startOfDay();
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private static function preview(Get $get, Employee $record): ?array
    {
        $date = self::date($get('joining_date'));

        return $date === null ? null : app(JoiningDateCorrections::class)->preview($record, $date, auth()->user());
    }

    private static function review(Get $get, Employee $record): Outcome
    {
        $outcome = Outcome::make('What happens when you correct it')->data('joining-date-review');
        $p = self::preview($get, $record);
        if ($p === null) {
            return $outcome->headline('Choose the date first.');
        }
        if ($p['refusal'] !== null) {
            return $outcome->headline('The date cannot be corrected')->status('blocked', 'Not possible')->problems('blocked', $p['refusal']);
        }
        $day = fn (Carbon $date): string => $date->format('d M Y');
        $outcome->headline($day($p['old']).' → '.$day($p['new']))->status($p['todo'] === [] ? 'clear' : 'warning', $p['todo'] === [] ? 'Ready' : 'Read first')
            ->change('Joining date', $day($p['old']), $day($p['new']));
        if ($p['probation'] !== null) {
            $outcome->change('Probation ends', $day($record->probation_end_date), $day($p['probation']));
        }
        foreach ($p['moves'] as $label) {
            $outcome->change($label.' starts', $day($p['old']), $day($p['new']));
        }
        foreach ($p['leave'] as $l) {
            if (! $l['check'] || abs($l['days']) >= 0.005) {
                $outcome->fact($l['name'], ($l['days'] > 0 ? '+' : '').rtrim(rtrim(IndianNumber::format($l['days'], 2), '0'), '.').' days');
            }
        }
        if ($p['salary'] !== null) {
            $outcome->fact('Salary starts', $day($p['old']), $p['salary_refusal']);
        }
        $outcome->fact('Reason', (string) $get('reason'));
        if ($p['todo'] !== []) {
            $outcome->problems('warning', 'Left for you', $p['todo']);
        }

        return $outcome;
    }
}
