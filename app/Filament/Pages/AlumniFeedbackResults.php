<?php

namespace App\Filament\Pages;

use App\Domain\Alumni\Services\AlumniFeedbackAnalytics;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Alumni feedback results (alumni.feedback): one ended quarter at a time, small groups suppressed (AlumniFeedbackAnalytics). */
class AlumniFeedbackResults extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedStar;

    protected static string|UnitEnum|null $navigationGroup = 'Alumni';

    protected static ?string $navigationLabel = 'Alumni feedback';

    protected static ?string $title = 'Alumni feedback';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'alumni-feedback';

    protected string $view = 'filament.pages.alumni-feedback-results';

    public string $period = '';

    public static function canAccess(): bool
    {
        return app(AlumniFeedbackAnalytics::class)->canView(auth()->user());
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->period = $this->periods()[0]['key'];
    }

    /** @return list<array{key: string, label: string, from: string, to: string}> */
    public function periods(): array
    {
        return app(AlumniFeedbackAnalytics::class)->periods();
    }

    /** @return array<string, mixed> */
    public function results(): array
    {
        $analytics = app(AlumniFeedbackAnalytics::class);
        $period = in_array($this->period, array_column($this->periods(), 'key'), true) ? $this->period : $this->periods()[0]['key'];

        return $analytics->results(auth()->user(), $period);
    }
}
