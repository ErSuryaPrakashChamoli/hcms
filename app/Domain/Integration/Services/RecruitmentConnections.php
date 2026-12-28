<?php

namespace App\Domain\Integration\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Models\AuditEvent;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Services\RecruitmentHandOvers;
use App\Domain\Enterprise\Models\WebhookDelivery;
use App\Domain\Enterprise\Models\WebhookEndpoint;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Identity\Support\PermissionName;
use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\ApiKey;
use App\Domain\Integration\Models\InboundEvent;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Organisation\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * RMS integration (docs/architecture/rms-integration.md §Connection): one recruitment system connected to one organisation
 * through the Integration Hub. Each organisation connects its own; nothing is shared between organisations.
 *
 * connect() creates, in one step: the integration (kind recruitment, signature required, only the recruitment events), an
 * API key bound to it (scopes integrations.write and integrations.read), its signing secret, and — with a receiver URL — a
 * webhook endpoint bound to the integration, subscribed to the four events the recruitment system needs. The API key, the
 * signing secret and the webhook secret are returned once (stored hashed or encrypted; never shown again; rotate to replace).
 *
 * Settings: the companies it may hire into, when the joiner is created (offer released | offer accepted) and the
 * pre-boarding invitation preference (kept; joiners get no sign-in before their first day — owner decision WRK-7).
 */
final class RecruitmentConnections
{
    public const KIND = 'recruitment';

    /** Employee intake: the formal hand-over is first (the recommended trigger); the earlier two are kept for connections using them. */
    public const CREATE_ON = ['handed_over' => 'When the recruitment system hands the candidate over', 'offer_accepted' => 'When the candidate accepts',
        'offer_released' => 'When the offer is released'];

    /** What the recruitment system's receiver is subscribed to. */
    public const WEBHOOK_EVENTS = ['employee.created', 'employee.joined', 'employee.not_joined', 'employee.joining_date_changed',
        // Employee intake: how a hand-over ended when it did not create a joiner, and documents HR asks to be sent again.
        'handover.on_hold', 'handover.rejected', 'document.correction_requested',
        // Contract 1.4: what happened to a separation it raised, and every exit of a person it handed over.
        'employee.separation_started', 'employee.separation_rejected', 'employee.separation_withdrawn', 'employee.separation_date_changed', 'employee.separation_completed'];

    public const PERMISSIONS = ['integration.manage', 'api_key.manage', 'webhook.manage'];

    public function __construct(private readonly IntegrationSystems $systems, private readonly ApiKeys $keys, private readonly AuditRecorder $audit) {}

    /**
     * @param  array{code: string, name: string, company_ids: list<int>, create_on: string, invite_preboarding?: bool, assign_salary?: bool, webhook_url?: ?string}  $data
     * @return array{system: IntegrationSystem, api_key: string, signing_secret: string, webhook_secret: string, endpoint: WebhookEndpoint}
     */
    public function connect(array $data, User $actor): array
    {
        $this->authorise($actor);
        $settings = $this->settings($data);
        $url = trim((string) ($data['webhook_url'] ?? ''));

        return DB::transaction(function () use ($data, $actor, $settings, $url) {
            $key = $this->keys->issue('Recruitment: '.mb_substr((string) $data['name'], 0, 60), ['integrations.write', 'integrations.read'], null,
                ['created_by' => $actor->id, 'actor' => $actor, 'description' => 'Recruitment system connection (Integration Hub)']);
            $created = $this->systems->create(['code' => $data['code'], 'name' => $data['name'], 'kind' => self::KIND, 'require_signature' => true,
                'api_key_id' => $key['key']->id, 'allowed_event_types' => RecruitmentHandOvers::EVENT_TYPES], $actor);
            $system = $created['system'];
            // The webhook secret is issued now even without the receiver URL: the recruitment system needs it before it
            // shows its URL. Webhooks wait until the URL is entered (WebhookEndpoint::awaitingUrl).
            [$endpoint, $webhookSecret] = $this->newEndpoint($system, $url);
            $settings['webhook_endpoint_id'] = $endpoint->id;
            $system->update(['settings' => $settings]);
            $this->audit->record(AuditAction::RecruitmentConnectionCreated, 'integration', $system, [], null, actor: $actor,
                metadata: ['code' => $system->code, 'company_ids' => $settings['company_ids'], 'create_on' => $settings['create_on'], 'webhook' => $url !== '']);

            return ['system' => $system->refresh(), 'api_key' => $key['plaintext'], 'signing_secret' => $created['secret'], 'webhook_secret' => $webhookSecret, 'endpoint' => $endpoint];
        });
    }

    /** Companies, trigger and invitation preference (audited through the model). @param  array<string, mixed>  $data */
    public function updateSettings(IntegrationSystem $system, array $data, User $actor): IntegrationSystem
    {
        $this->authorise($actor, $system);
        $settings = $this->settings($data + ['code' => $system->code, 'name' => $system->name]);
        $changes = ['settings' => array_replace((array) ($system->settings ?? []), $settings)];
        // A connection made before the formal hand-over existed lists the event types it accepts without it.
        $allowed = (array) ($system->allowed_event_types ?? []);
        if ($settings['create_on'] === 'handed_over' && $allowed !== [] && ! in_array('candidate.handed_over', $allowed, true)) {
            $changes['allowed_event_types'] = [...$allowed, 'candidate.handed_over'];
        }
        $system->update($changes);

        return $system->refresh();
    }

    /**
     * The recruitment system's receiver: created, or its address changed. A new endpoint returns its secret (once).
     *
     * @return array{endpoint: WebhookEndpoint, secret: ?string}
     */
    public function setWebhook(IntegrationSystem $system, string $url, User $actor): array
    {
        $this->authorise($actor, $system);
        $endpoint = $this->endpoint($system);
        if ($endpoint !== null) {
            $held = $endpoint->awaitingUrl();
            $endpoint->update(['url' => trim($url), 'status' => 'active']);
            if ($held) {
                // The webhooks held for the missing URL go out on the next run, oldest first.
                WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->where('status', 'pending')->update(['next_attempt_at' => now()]);
            }

            return ['endpoint' => $endpoint->refresh(), 'secret' => null];
        }

        return DB::transaction(function () use ($system, $url) {
            [$endpoint, $secret] = $this->newEndpoint($system, trim($url));
            $system->update(['settings' => array_replace((array) ($system->settings ?? []), ['webhook_endpoint_id' => $endpoint->id])]);

            return ['endpoint' => $endpoint, 'secret' => $secret];
        });
    }

    /** A new API key for the connection (the old one stops at once). @return string the plaintext key, shown once */
    public function rotateApiKey(IntegrationSystem $system, User $actor, string $reason): string
    {
        $this->authorise($actor, $system);
        $old = $system->api_key_id !== null ? ApiKey::query()->find($system->api_key_id) : null;

        return DB::transaction(function () use ($system, $actor, $reason, $old) {
            $issued = $old !== null && $old->isUsable() ? $this->keys->regenerate($old, $actor, $reason)
                : $this->keys->issue('Recruitment: '.mb_substr($system->name, 0, 60), ['integrations.write', 'integrations.read'], null, ['created_by' => $actor->id, 'actor' => $actor]);
            $system->update(['api_key_id' => $issued['key']->id]);

            return $issued['plaintext'];
        });
    }

    /** Pause (nothing is accepted: 409 integration_inactive) or resume the connection. */
    public function setActive(IntegrationSystem $system, bool $active, User $actor): IntegrationSystem
    {
        $this->authorise($actor, $system);
        $this->systems->update($system, ['status' => $active ? 'active' : 'paused'], $actor);
        $this->endpoint($system)?->update(['status' => $active ? 'active' : 'paused']);

        return $system->refresh();
    }

    public function endpoint(IntegrationSystem $system): ?WebhookEndpoint
    {
        $id = $system->setting('webhook_endpoint_id');

        return ($id !== null ? WebhookEndpoint::query()->whereKey((int) $id)->first() : null)
            ?? WebhookEndpoint::query()->where('integration_system_id', $system->id)->orderBy('id')->first();
    }

    /**
     * What the connection page shows: health, counts and the last moments (no secrets, no personal data).
     *
     * @return array<string, mixed>
     */
    public function health(IntegrationSystem $system): array
    {
        $events = InboundEvent::query()->where('integration_system_id', $system->id);
        $counts = (clone $events)->selectRaw('status, count(*) as aggregate')->groupBy('status')->toBase()->pluck('aggregate', 'status')->map(fn ($n) => (int) $n)->all();
        $endpoint = $this->endpoint($system);
        $deliveries = $endpoint !== null ? WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id) : null;
        $authFailures = AuditEvent::query()->where('action', AuditAction::IntegrationSignatureRejected->value)
            ->where('entity_type', $system->getMorphClass())->where('entity_id', (string) $system->id)->where('occurred_at', '>=', now()->subDay())->count();
        $failedDeliveries = $deliveries !== null ? (clone $deliveries)->whereIn('status', WebhookDelivery::FAILED)->whereNull('acknowledged_at')->count() : 0;
        $lastEvent = (clone $events)->latest('received_at')->value('received_at');

        $state = match (true) {
            ! $system->isActive() => 'disabled',
            $authFailures > 0 => 'auth_failure',
            $endpoint === null || $endpoint->awaitingUrl() => 'receiver_missing',
            $failedDeliveries > 0 => 'delivery_failure',
            default => 'connected',
        };

        return [
            'state' => $state,
            'last_communication' => collect([$lastEvent, $system->last_tested_at, $endpoint?->last_delivered_at])->filter()->map(fn ($d) => Carbon::parse($d))->max(),
            'last_success' => (clone $events)->where('status', 'succeeded')->latest('processed_at')->value('processed_at'),
            'last_tested_at' => $system->last_tested_at,
            'auth_failures_24h' => $authFailures,
            'counts' => [
                'total' => array_sum($counts),
                'processed' => $counts['succeeded'] ?? 0,
                'pending' => ($counts['received'] ?? 0) + ($counts['processing'] ?? 0) + ($counts['retrying'] ?? 0),
                'failed' => ($counts['failed'] ?? 0) + ($counts['dead_letter'] ?? 0),
                'needs_review' => $counts['needs_review'] ?? 0,
            ],
            'webhook' => $endpoint === null ? null : [
                'status' => $endpoint->status,
                'last_delivered_at' => $endpoint->last_delivered_at,
                'pending' => (clone $deliveries)->where('status', 'pending')->count(),
                'failed' => $failedDeliveries,
                'delivered' => (clone $deliveries)->where('status', 'delivered')->count(),
            ],
            'hand_overs' => RecruitmentHandOver::query()->withoutGlobalScope(AccessScope::class)->where('integration_system_id', $system->id)->selectRaw('status, count(*) as aggregate')->groupBy('status')
                ->toBase()->pluck('aggregate', 'status')->map(fn ($n) => (int) $n)->all(),
        ];
    }

    /** @return array{0: WebhookEndpoint, 1: string} */
    private function newEndpoint(IntegrationSystem $system, string $url): array
    {
        $secret = 'whsec_'.Str::random(40);
        $endpoint = WebhookEndpoint::query()->create(['name' => mb_substr($system->name, 0, 80).' (recruitment)', 'url' => $url, 'secret' => $secret,
            'events' => self::WEBHOOK_EVENTS, 'status' => 'active', 'integration_system_id' => $system->id]);

        return [$endpoint, $secret];
    }

    /** @return array{company_ids: list<int>, create_on: string, invite_preboarding: bool, assign_salary: bool} */
    private function settings(array $data): array
    {
        $ids = array_values(array_unique(array_map('intval', array_filter((array) ($data['company_ids'] ?? []), fn ($v) => filled($v)))));
        if ($ids === []) {
            throw new IntegrationRejected('Choose at least one company the recruitment system may hire into.');
        }
        if (Company::query()->whereKey($ids)->count() !== count($ids)) {
            throw new IntegrationRejected('A chosen company does not exist.');
        }
        $createOn = (string) ($data['create_on'] ?? 'offer_released');
        if (! array_key_exists($createOn, self::CREATE_ON)) {
            throw new IntegrationRejected('Choose when the joiner is created.');
        }

        return ['company_ids' => $ids, 'create_on' => $createOn, 'invite_preboarding' => (bool) ($data['invite_preboarding'] ?? false),
            // Owner, 2026-12-28: a salary approved in recruitment is not approved again here.
            'assign_salary' => (bool) ($data['assign_salary'] ?? true)];
    }

    private function authorise(User $actor, ?IntegrationSystem $system = null): void
    {
        foreach (self::PERMISSIONS as $permission) {
            if (! $actor->hasPermission($permission)) {
                throw new IntegrationRejected('This needs '.PermissionName::phrase($permission).'.', 'forbidden', 403);
            }
        }
        if ($system !== null && $system->kind !== self::KIND) {
            throw new IntegrationRejected('That integration is not a recruitment system.', 'forbidden', 403);
        }
    }
}
