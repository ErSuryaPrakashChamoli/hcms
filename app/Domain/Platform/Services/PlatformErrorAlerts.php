<?php

namespace App\Domain\Platform\Services;

use App\Domain\Identity\Enums\UserStatus;
use App\Domain\Identity\Models\User;
use App\Domain\Integration\Support\PayloadGuard;
use App\Domain\Platform\Models\PlatformError;
use App\Domain\Platform\Notifications\PlatformErrorAlert;
use App\Filament\Pages\PlatformErrorsPage;
use App\Support\Http\SafeHttp;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Operability: alerts platform operators to errors the reporter marked (alert_pending): a new fingerprint, a spike
 * (HUMIQ_ERROR_SPIKE_THRESHOLD occurrences within HUMIQ_ERROR_SPIKE_WINDOW_MINUTES, at most once per
 * HUMIQ_ERROR_ALERT_COOLDOWN_MINUTES) or a resolved error occurring again. Run every minute by humiq:errors:alert.
 *
 * - Each alert is claimed with a conditional update before it is sent, so two runs never send it twice.
 * - Channels: in-app (every active operator), e-mail (HUMIQ_ERROR_ALERT_MAIL) and a generic JSON webhook
 *   (HUMIQ_ERROR_ALERT_WEBHOOK_URL, through SafeHttp; off when empty).
 * - A channel that fails is logged (never reported, so an alert failure cannot raise more alerts) and the others go on;
 *   the error stays listed on the screen.
 */
final class PlatformErrorAlerts
{
    private const BATCH = 20;

    public const KINDS = ['new' => 'New', 'spike' => 'Spiking', 'regressed' => 'Back after resolved'];

    public function __construct(private readonly SafeHttp $http) {}

    /** @return int the number of errors alerted */
    public function send(): int
    {
        $claimed = collect();
        foreach (PlatformError::query()->whereNotNull('alert_pending')->orderBy('id')->limit(self::BATCH)->get() as $error) {
            $kind = (string) $error->alert_pending;
            $won = PlatformError::query()->whereKey($error->getKey())->where('alert_pending', $kind)->update(['alert_pending' => null, 'alerted_at' => now()]);
            if ($won === 1) {
                $claimed->push(['error' => $error, 'kind' => $kind]);
            }
        }
        if ($claimed->isEmpty()) {
            return 0;
        }

        $url = $this->screenUrl();
        $subject = $this->subject($claimed);
        $lines = $claimed->map(fn (array $a) => $this->line($a['error'], $a['kind']))->all();
        $operators = User::query()->where('is_platform_admin', true)->whereNull('tenant_id')->where('status', UserStatus::Active->value)->orderBy('id')->get();

        foreach ($operators as $operator) {
            $this->attempt('in-app', fn () => $operator->notifyNow(Notification::make()->danger()->title($subject)->body(implode("\n", $lines))
                ->icon('heroicon-o-bug-ant')->actions([Action::make('open')->label('Open errors')->url($url)])->toDatabase()));
            if ((bool) config('humiq.errors.alert_mail', true)) {
                $this->attempt('mail', fn () => $operator->notifyNow(new PlatformErrorAlert($subject, $lines, $url)));
            }
        }
        $this->webhook($claimed, $url);

        return $claimed->count();
    }

    public function line(PlatformError $error, string $kind): string
    {
        return (self::KINDS[$kind] ?? $kind).': '.$error->shortClass().' · '.Str::limit($error->message, 160).' ('.$error->file.':'.$error->line.') · '
            .$error->occurrences.' time(s)';
    }

    /** @param  Collection<int, array{error: PlatformError, kind: string}>  $claimed */
    private function subject(Collection $claimed): string
    {
        $counts = $claimed->countBy('kind')->map(fn (int $n, string $kind) => $n.' '.strtolower(self::KINDS[$kind] ?? $kind))->implode(', ');

        return 'HumIQ errors ('.app()->environment().'): '.$counts;
    }

    /** @param  Collection<int, array{error: PlatformError, kind: string}>  $claimed */
    private function webhook(Collection $claimed, string $url): void
    {
        $destination = (string) config('humiq.errors.alert_webhook_url', '');
        if ($destination === '') {
            return;
        }
        $payload = PayloadGuard::clean([
            'event' => 'humiq.errors.alert',
            'environment' => app()->environment(),
            'sent_at' => now()->toIso8601String(),
            'screen' => $url,
            'errors' => $claimed->map(fn (array $a) => [
                'kind' => $a['kind'],
                'class' => $a['error']->exception_class,
                'message' => $a['error']->message,
                'location' => $a['error']->file.':'.$a['error']->line,
                'occurrences' => $a['error']->occurrences,
                'first_seen_at' => $a['error']->first_seen_at?->toIso8601String(),
                'last_seen_at' => $a['error']->last_seen_at?->toIso8601String(),
                'source' => $a['error']->last_source,
                'context' => $a['error']->last_context,
            ])->values()->all(),
        ]);
        $this->attempt('webhook', function () use ($destination, $payload) {
            $response = $this->http->to($destination)->timeout(5)->connectTimeout(3)->acceptJson()->asJson()->post($destination, $payload);
            if (! $response->successful()) {
                Log::warning('Error alert not delivered', ['channel' => 'webhook', 'status' => $response->status(), 'destination' => SafeHttp::redact($destination)]);
            }
        }, SafeHttp::redact($destination));
    }

    private function attempt(string $channel, callable $send, ?string $destination = null): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            Log::warning('Error alert not delivered', array_filter(['channel' => $channel, 'exception' => $e::class, 'destination' => $destination]));
        }
    }

    private function screenUrl(): string
    {
        return (string) rescue(fn () => PlatformErrorsPage::getUrl(panel: 'admin'), url('/admin/platform-errors'), false);
    }
}
