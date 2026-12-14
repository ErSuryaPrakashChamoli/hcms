<?php

namespace App\Filament\Pages;

use App\Domain\Career\Services\SkillMatrix;
use App\Domain\People\Models\Skill;
use App\Filament\Support\TalentActions;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * Skill matrix: people × skills, the level each person's role requires against their best-evidenced level, colour-coded.
 * Who appears is decided by SkillMatrix (organisation scope with skills.view, else only the people one manages);
 * the filters only narrow that. Export needs skills.export and is audited.
 */
class SkillMatrixPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Talent';

    protected static ?string $navigationLabel = 'Skill matrix';

    protected static ?string $title = 'Skill matrix';

    protected static ?string $slug = 'skill-matrix';

    protected static ?int $navigationSort = 45;

    protected string $view = 'filament.pages.skill-matrix';

    public ?int $unit = null;

    public ?int $role = null;

    public ?int $skill = null;

    public bool $gapsOnly = false;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user !== null && app(SkillMatrix::class)->scopeFor($user) !== null;
    }

    /** @return array{organisation_node_id: ?int, designation_id: ?int, skill_ids: list<int>, gaps_only: bool} */
    public function matrixFilters(): array
    {
        return ['organisation_node_id' => $this->unit, 'designation_id' => $this->role, 'skill_ids' => $this->skill ? [$this->skill] : [], 'gaps_only' => $this->gapsOnly];
    }

    /** @return array<string, mixed> */
    public function getMatrix(): array
    {
        return app(SkillMatrix::class)->build(auth()->user(), $this->matrixFilters());
    }

    /** @return array<string, array<int|string, string>> */
    public function getFilterOptions(): array
    {
        return [
            'unit' => TalentActions::nodeOptions(),
            'role' => TalentActions::designationOptions(),
            'skill' => Skill::query()->orderBy('name')->limit(1000)->pluck('name', 'id')->all(),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export')->label('Export (CSV)')->icon(Heroicon::OutlinedArrowDownTray)->color('gray')
                ->visible(fn () => auth()->user()?->can('skills.export') ?? false)
                ->requiresConfirmation()->modalDescription('The export is audited.')
                ->action(fn () => $this->export()),
        ];
    }

    public function export(): ?StreamedResponse
    {
        try {
            $csv = app(SkillMatrix::class)->export(auth()->user(), $this->matrixFilters());
        } catch (RuntimeException $e) {
            Notification::make()->danger()->title('Not allowed')->body($e->getMessage())->send();

            return null;
        }

        return response()->streamDownload(fn () => print ($csv), 'skill-matrix-'.now()->toDateString().'.csv', ['Content-Type' => 'text/csv']);
    }
}
