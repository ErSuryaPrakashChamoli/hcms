<?php

namespace App\Filament\Pages;

use App\Domain\Platform\Models\PlatformError;
use App\Domain\Platform\Services\PlatformErrors;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Url;
use RuntimeException;
use UnitEnum;

/**
 * Operability: errors recorded by the error reporter (one row per fingerprint: count, first and last seen, where, tenant,
 * route / job / command, redacted sample). Platform operators only; "Mark resolved" is reasoned and audited in its
 * service. A resolved error that occurs again opens again and alerts.
 */
class PlatformErrorsPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBugAnt;

    protected static string|UnitEnum|null $navigationGroup = 'Platform';

    protected static ?string $navigationLabel = 'Errors';

    protected static ?string $title = 'Errors';

    protected static ?string $slug = 'platform-errors';

    protected static ?int $navigationSort = 7;

    protected string $view = 'filament.pages.platform-errors';

    #[Url]
    public string $status = PlatformError::OPEN;

    #[Url]
    public ?string $source = null;

    #[Url]
    public ?int $error = null;

    public int $limit = 100;

    public static function canAccess(): bool
    {
        return auth()->user()?->isPlatformAdmin() ?? false;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /** @return Collection<int, PlatformError> */
    public function errorRows(): Collection
    {
        return app(PlatformErrors::class)->list($this->status === 'all' ? null : $this->status, $this->source ?: null, $this->limit);
    }

    /**
     * @param  iterable<PlatformError>  $errors
     * @return array<int, string>
     */
    public function tenantNames(iterable $errors): array
    {
        return app(PlatformErrors::class)->tenantNames($errors);
    }

    public function selectedError(): ?PlatformError
    {
        return $this->error === null ? null : app(PlatformErrors::class)->find($this->error);
    }

    public function showMore(): void
    {
        $this->limit = min(500, $this->limit + 100);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('resolve')
                ->label('Mark resolved')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->visible(fn () => $this->selectedError()?->status === PlatformError::OPEN)
                ->schema([Textarea::make('reason')->required()->minLength(5)->maxLength(1000)])
                ->action(function (array $data, PlatformErrors $errors) {
                    try {
                        $errors->resolve($this->selectedError() ?? throw new RuntimeException('This error is no longer listed.'), auth()->user(), $data['reason']);
                        Notification::make()->success()->title('Marked resolved')->send();
                    } catch (RuntimeException $e) {
                        Notification::make()->danger()->title($e->getMessage())->send();
                    }
                }),
        ];
    }
}
