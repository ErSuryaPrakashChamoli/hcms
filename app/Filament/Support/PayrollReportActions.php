<?php

namespace App\Filament\Support;

use App\Domain\Experience\Services\SavedViews;
use App\Domain\Payroll\Models\PayrollRun;
use App\Domain\Payroll\Services\PayrollReport;
use App\Filament\Support\Actions\PeopleAction;
use App\Filament\Support\Actions\PeopleBulkAction;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Owner, 2026-12-29: a payroll run's salaries as a file (PayrollReport): the two ready layouts in one click, or any columns
 * the person picks, which they can keep under a name for the next month (their own SavedViews).
 */
final class PayrollReportActions
{
    public const REGISTER = 'payroll_report';

    /**
     * The Download menu of the employees table; $people gives the employees the table shows.
     *
     * @param  Closure(): PayrollRun  $run
     * @param  Closure(): list<int>  $people
     */
    public static function menu(Closure $run, Closure $people): ActionGroup
    {
        $ready = fn (string $name, string $layout, string $format) => Action::make($name)->label(PayrollReport::LAYOUTS[$layout].' ('.PayrollReport::FORMATS[$format].')')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->action(fn () => self::download($run(), app(PayrollReport::class)->layout($layout, $run()), $layout, $format, $people(), 'table'));

        return ActionGroup::make([
            $ready('downloadEntries', 'full', 'csv'),
            $ready('downloadBreakup', 'salary', 'csv'),
            $ready('downloadEntriesExcel', 'full', 'xlsx'),
            $ready('downloadBreakupExcel', 'salary', 'xlsx'),
            self::form(PeopleAction::make('downloadColumns'), $run)->label('Choose columns')->icon(Heroicon::OutlinedViewColumns)
                ->action(fn (array $data, Action $action) => self::fromForm($run(), $data, $people(), 'table', $action)),
        ])->label('Download')->icon(Heroicon::OutlinedArrowDownTray)->button()->color('gray')->dropdownWidth(Width::ExtraSmall);
    }

    /** @param  Closure(): PayrollRun  $run */
    public static function selected(Closure $run): BulkAction
    {
        return self::form(PeopleBulkAction::make('downloadSelected'), $run)->label('Download')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->action(fn (Collection $records, array $data, BulkAction $action) => self::fromForm($run(), $data, $records->pluck('employee_id')->map(fn ($id) => (int) $id)->all(), 'selected', $action));
    }

    /** Everybody in the run; the record is the run. */
    public static function run(string $name = 'report'): Action
    {
        return self::form(PeopleAction::make($name), null)->label('Download report')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
            ->visible(fn (?PayrollRun $record) => $record?->calculated_at !== null && (auth()->user()?->can('payroll.view') ?? false))
            ->action(fn (PayrollRun $record, array $data, Action $action) => self::fromForm($record, $data, null, 'all', $action));
    }

    /** One ready layout of everybody in the run, without a menu (the files of Run payroll). */
    public static function ready(PayrollRun $run, string $layout, string $format): StreamedResponse
    {
        abort_unless(array_key_exists($layout, PayrollReport::LAYOUTS) && array_key_exists($format, PayrollReport::FORMATS), 404);

        return self::download($run, app(PayrollReport::class)->layout($layout, $run), $layout, $format, null, 'all');
    }

    // --- The form ----------------------------------------------------------------------------------------------------

    /**
     * @template T of PeopleAction|PeopleBulkAction
     *
     * @param  T  $action
     * @return T
     */
    private static function form(Action $action, ?Closure $run): Action
    {
        return $action->oneScreen()->modalHeading('Payroll report')->modalWidth(Width::FiveExtraLarge)->modalSubmitActionLabel('Download')
            ->fillForm(fn (Action $action) => ['layout' => 'salary', 'format' => 'csv', 'columns' => self::chosen('salary', self::runOf($run, $action))])
            ->schema(fn (Action $action) => self::schema(self::runOf($run, $action)));
    }

    private static function runOf(?Closure $run, Action $action): PayrollRun
    {
        $found = $run !== null ? $run() : $action->getRecord();
        abort_unless($found instanceof PayrollRun, 404);

        return $found;
    }

    /** @return list<Component> */
    private static function schema(PayrollRun $run): array
    {
        $views = app(SavedViews::class);
        $groups = app(PayrollReport::class)->groups($run, auth()->user());

        return [
            Section::make()->columns(3)->compact()->schema([
                Select::make('layout')->label('Start from')->selectablePlaceholder(false)->live()
                    ->options(function () use ($views) {
                        $saved = collect($views->for(auth()->user(), self::REGISTER))->mapWithKeys(fn (array $v) => ['view:'.$v['id'] => $v['name']])->all();

                        return $saved === [] ? PayrollReport::LAYOUTS : ['Ready' => PayrollReport::LAYOUTS, 'Saved' => $saved];
                    })
                    ->afterStateUpdated(fn (?string $state, $set) => $set('columns', self::chosen((string) $state, $run)))
                    ->hintAction(Action::make('deleteLayout')->label('Delete')->color('danger')->visible(fn ($get) => str_starts_with((string) $get('layout'), 'view:'))
                        ->action(function ($get, $set) use ($views, $run) {
                            $views->delete(auth()->user(), self::REGISTER, substr((string) $get('layout'), 5));
                            $set('layout', 'salary');
                            $set('columns', self::chosen('salary', $run));
                        })),
                ToggleButtons::make('format')->label('File')->options(PayrollReport::FORMATS)->grouped()->required(),
                TextInput::make('save_as')->label('Save these columns as')->maxLength(60)->placeholder('Optional'),
            ]),
            ...collect($groups)->filter(fn (array $g) => $g['columns'] !== [])->map(fn (array $group, string $key) => Section::make($group['label'])->compact()->schema([
                CheckboxList::make("columns.{$key}")->hiddenLabel()->options($group['columns'])->columns(['default' => 1, 'sm' => 2, 'lg' => 4])->bulkToggleable(),
            ]))->values()->all(),
        ];
    }

    /** @return array<string, list<string>> the columns of a ready or saved layout, by group */
    private static function chosen(string $layout, PayrollRun $run): array
    {
        $report = app(PayrollReport::class);
        $columns = str_starts_with($layout, 'view:')
            ? $report->unpack(array_values(array_filter((array) (app(SavedViews::class)->find(auth()->user(), self::REGISTER, substr($layout, 5))['filters']['columns'] ?? []), is_string(...))), $run)
            : $report->layout(array_key_exists($layout, PayrollReport::LAYOUTS) ? $layout : 'salary', $run);

        return array_map(fn (array $g) => array_values(array_intersect(array_map(strval(...), array_keys($g['columns'])), $columns)), $report->groups($run, auth()->user()));
    }

    /** @param  list<int>|null  $people */
    private static function fromForm(PayrollRun $run, array $data, ?array $people, string $selection, Action $action): ?StreamedResponse
    {
        $columns = array_merge(...array_values(array_map(fn ($c) => array_values((array) $c), (array) ($data['columns'] ?? []))), ...[[]]);
        $layout = (string) ($data['layout'] ?? 'salary');
        $name = trim((string) ($data['save_as'] ?? ''));
        try {
            if ($columns === []) {
                throw new RuntimeException('Choose at least one column.');
            }
            if ($name !== '') {
                app(SavedViews::class)->save(auth()->user(), self::REGISTER, $name, ['filters' => ['columns' => app(PayrollReport::class)->pack($columns, $run)]]);
            }

            return self::download($run, $columns, $name !== '' ? $name : self::nameOf($layout, $columns, $run), (string) $data['format'], $people, $selection);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Not downloaded')->body($e->getMessage())->send();
            $action->halt();

            return null;
        }
    }

    /** A ready layout keeps its name only while its columns are the ones it has. */
    private static function nameOf(string $layout, array $columns, PayrollRun $run): string
    {
        if (str_starts_with($layout, 'view:')) {
            return (string) (app(SavedViews::class)->find(auth()->user(), self::REGISTER, substr($layout, 5))['name'] ?? 'report');
        }
        $own = array_merge(...array_values(self::chosen($layout, $run)));

        return array_diff($own, $columns) === [] && array_diff($columns, $own) === [] ? $layout : 'report';
    }

    /** @param  list<int>|null  $people */
    private static function download(PayrollRun $run, array $columns, string $name, string $format, ?array $people, string $selection): StreamedResponse
    {
        abort_unless(auth()->user()?->can('payroll.view') ?? false, 403);
        $report = app(PayrollReport::class);
        $file = $report->file($run, $columns, $format, auth()->user(), $people, $selection);

        return response()->streamDownload(fn () => print ($file), $report->fileName($run, PayrollReport::LAYOUTS[$name] ?? $name, $format),
            ['Content-Type' => $format === 'csv' ? 'text/csv' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }
}
