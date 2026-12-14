<?php

namespace App\Filament\Pages;

use App\Domain\Attendance\Services\TeamAttendanceRegister;
use App\Domain\Experience\Services\RoleLens;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Url;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * A manager's monthly team attendance register (TeamAttendanceRegister): days across, the team down, each day's
 * attendance code and the month's totals per person. Managers (with current reports) holding attendance.team_register;
 * the download needs attendance.team_export and is audited.
 */
class TeamAttendance extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Me';

    protected static ?string $navigationLabel = 'Team attendance';

    protected static ?string $title = 'Team attendance';

    protected static ?string $slug = 'team-attendance';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.team-attendance';

    #[Url]
    public string $month = '';

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && app(TeamAttendanceRegister::class)->mayView($user) && app(RoleLens::class)->has($user, RoleLens::MANAGER);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        if (! in_array($this->month, $this->months(), true)) {
            $this->month = $this->months()[0];
        }
    }

    /** @return array<string, string> Y-m => "December 2026" */
    public function monthOptions(): array
    {
        return collect($this->months())->mapWithKeys(fn (string $m) => [$m => Carbon::parse($m.'-01')->format('F Y')])->all();
    }

    /** @return list<string> */
    public function months(): array
    {
        return app(TeamAttendanceRegister::class)->months();
    }

    /** @return array<string, mixed> */
    public function register(): array
    {
        $month = in_array($this->month, $this->months(), true) ? $this->month : $this->months()[0];

        return app(TeamAttendanceRegister::class)->register(auth()->user(), $month);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')->label('Download CSV')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->visible(fn () => app(TeamAttendanceRegister::class)->mayExport(auth()->user()))
                ->action(fn () => $this->download()),
        ];
    }

    public function download(): ?StreamedResponse
    {
        abort_unless(static::canAccess(), 403);
        try {
            $csv = app(TeamAttendanceRegister::class)->csv(auth()->user(), $this->month);
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Not allowed')->body($e->getMessage())->send();

            return null;
        }

        return response()->streamDownload(fn () => print ($csv), 'team-attendance-'.$this->month.'.csv', ['Content-Type' => 'text/csv']);
    }
}
