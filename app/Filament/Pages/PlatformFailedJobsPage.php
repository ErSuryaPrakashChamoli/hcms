<?php

namespace App\Filament\Pages;

use App\Domain\Platform\Services\FailedJobs;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use RuntimeException;
use UnitEnum;

/**
 * Operability: failed queue jobs for platform operators: queue, job, tenant (when the payload carries one), when, the
 * exception's first line; one job's detail with its payload redacted; retry or forget one or many, with a reason, audited
 * on the platform chain (FailedJobs). Tenants never reach it.
 */
class PlatformFailedJobsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    protected static ?string $navigationLabel = 'Failed jobs';

    protected static ?string $title = 'Failed jobs';

    protected static ?string $slug = 'platform-failed-jobs';

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.pages.platform-failed-jobs';

    #[Url]
    public ?string $queue = null;

    #[Url]
    public ?string $job = null;

    /** @var list<string> uuids ticked on the list */
    public array $selected = [];

    public int $limit = 100;

    /** @var list<array<string, mixed>>|null */
    private ?array $rows = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isPlatformAdmin() ?? false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /** @return list<array<string, mixed>> */
    public function jobs(): array
    {
        return $this->rows ??= app(FailedJobs::class)->list($this->queue ?: null, $this->limit);
    }

    /** @return list<string> */
    public function queueOptions(): array
    {
        return app(FailedJobs::class)->queues();
    }

    /** @return array<string, mixed>|null */
    public function selectedJob(): ?array
    {
        return $this->job === null ? null : app(FailedJobs::class)->find($this->job);
    }

    public function updatedQueue(): void
    {
        $this->selected = [];
        $this->rows = null;
    }

    public function showMore(): void
    {
        $this->limit = min(500, $this->limit + 100);
        $this->rows = null;
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->operation('retrySelected', 'Retry selected', Heroicon::OutlinedArrowPath, 'retry', fn () => $this->selected, fn () => $this->selected !== []),
            $this->operation('forgetSelected', 'Forget selected', Heroicon::OutlinedTrash, 'forget', fn () => $this->selected, fn () => $this->selected !== [])->color('danger'),
            $this->operation('retryOne', 'Retry', Heroicon::OutlinedArrowPath, 'retry', fn () => [(string) $this->job], fn () => $this->job !== null && $this->selectedJob() !== null),
            $this->operation('forgetOne', 'Forget', Heroicon::OutlinedTrash, 'forget', fn () => [(string) $this->job], fn () => $this->job !== null && $this->selectedJob() !== null)->color('danger'),
        ];
    }

    /**
     * @param  'retry'|'forget'  $method
     * @param  callable(): list<string>  $uuids
     * @param  callable(): bool  $visible
     */
    private function operation(string $name, string $label, Heroicon $icon, string $method, callable $uuids, callable $visible): Action
    {
        return Action::make($name)
            ->label($label)
            ->icon($icon)
            ->visible($visible)
            ->modalDescription(fn () => count($uuids()).' job(s)')
            ->schema([Textarea::make('reason')->required()->minLength(5)->maxLength(1000)])
            ->action(function (array $data, FailedJobs $failed) use ($method, $uuids) {
                try {
                    $done = $failed->{$method}($uuids(), auth()->user(), $data['reason']);
                    Notification::make()->success()->title($done.' job(s) '.($method === 'retry' ? 'sent back to the queue' : 'forgotten'))->send();
                } catch (RuntimeException $e) {
                    Notification::make()->danger()->title($e->getMessage())->send();
                }
                $this->selected = [];
                $this->rows = null;
                if ($this->job !== null && $failed->find($this->job) === null) {
                    $this->job = null;
                }
            });
    }
}
