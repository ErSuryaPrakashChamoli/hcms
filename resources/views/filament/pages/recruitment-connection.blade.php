<x-filament-panels::page>
    {{-- RMS integration: one recruitment connection — health, events (with the needs-review answers), hand-overs, webhook deliveries. --}}
    @php
        $health = $this->health();
        $connection = $this->connection();
        $states = [
            'connected' => ['Connected', 'success'],
            'disabled' => ['Paused', 'gray'],
            'auth_failure' => ['Authentication failures', 'danger'],
            'delivery_failure' => ['Webhook failures', 'warning'],
            'receiver_missing' => ['Receiver URL missing', 'warning'],
        ];
        [$stateLabel, $stateColor] = $states[$health['state']] ?? [$health['state'], 'gray'];
        $when = fn ($at) => $at ? \Illuminate\Support\Carbon::parse($at)->format('d M Y, H:i') : '—';
    @endphp

    <x-filament::section>
        <div class="flex flex-wrap items-center gap-3">
            <x-filament::badge :color="$stateColor" size="lg">{{ $stateLabel }}</x-filament::badge>
            <span class="text-sm text-gray-600 dark:text-gray-300">Code <code>{{ $connection->code }}</code></span>
            <span class="text-sm text-gray-600 dark:text-gray-300">Last communication {{ $when($health['last_communication']) }}</span>
            <span class="text-sm text-gray-600 dark:text-gray-300">Last success {{ $when($health['last_success']) }}</span>
            <span class="text-sm text-gray-600 dark:text-gray-300">Last test {{ $when($health['last_tested_at']) }}</span>
            @if ($health['auth_failures_24h'] > 0)
                <span class="text-sm text-danger-600 dark:text-danger-400">{{ $health['auth_failures_24h'] }} refused signatures (24 h)</span>
            @endif
        </div>
        <dl class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-5">
            @foreach (['total' => 'Events', 'processed' => 'Processed', 'pending' => 'Pending', 'failed' => 'Failed', 'needs_review' => 'Needs review'] as $key => $label)
                <div class="rounded-lg border border-gray-200 p-3 dark:border-white/10" data-count="{{ $key }}">
                    <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                    <dd class="text-xl font-semibold">{{ $health['counts'][$key] }}</dd>
                </div>
            @endforeach
        </dl>
        <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
            Hires into {{ \App\Domain\Organisation\Models\Company::query()->whereKey($connection->permittedCompanyIds())->orderBy('name')->pluck('name')->implode(', ') ?: 'no company' }}
            · {{ \App\Domain\Integration\Services\RecruitmentConnections::CREATE_ON[$connection->setting('create_on', 'offer_released')] ?? '' }}
            · {{ $this->receiver() !== null ? 'Webhooks to '.$this->receiver() : 'No receiver URL yet' }}
        </p>
    </x-filament::section>

    {{ $this->table }}

    <x-filament::section heading="Hand-overs" collapsible>
        @php $handOvers = $this->handOvers(); @endphp
        @if ($handOvers->isEmpty())
            <p class="text-sm text-gray-500">None yet.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-gray-500">
                        <tr><th class="py-2 pe-4">Application</th><th class="pe-4">Offer</th><th class="pe-4">Employee</th><th class="pe-4">Status</th><th class="pe-4">Joining</th><th class="pe-4">Documents</th><th></th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($handOvers as $h)
                            @php
                                $docs = collect($h->documents ?? []);
                                $url = $this->employeeUrl($h->employee_id);
                            @endphp
                            <tr wire:key="ho-{{ $h->id }}">
                                <td class="py-2 pe-4"><code>{{ $h->application_reference }}</code></td>
                                <td class="pe-4">{{ $h->offer_reference ?? '—' }} <span class="text-xs text-gray-500">{{ $h->offer_status }}</span></td>
                                <td class="pe-4">
                                    @if ($h->employee)
                                        @if ($url)<a class="text-primary-600 hover:underline" href="{{ $url }}">{{ $h->employee->employee_code }}</a>@else{{ $h->employee->employee_code }}@endif
                                        @if ($h->returning)<x-filament::badge size="sm" color="info">Returning</x-filament::badge>@endif
                                    @else — @endif
                                </td>
                                <td class="pe-4">{{ \App\Domain\Employment\Models\RecruitmentHandOver::STATUSES[$h->status] ?? $h->status }}
                                    @if ($h->handed_over_at)<span class="block text-xs text-gray-500" title="{{ $h->handover_reference }}">Handed over {{ $h->handed_over_at->format('d M Y') }}</span>@endif
                                </td>
                                <td class="pe-4">{{ $h->expected_joining_date?->format('d M Y') ?? '—' }}</td>
                                <td class="pe-4">
                                    @if ($docs->isEmpty()) — @else
                                        {{ $docs->where('status', 'stored')->count() }}/{{ $docs->count() }} stored
                                        @if ($docs->whereIn('status', ['failed', 'refused'])->isNotEmpty())
                                            <span class="text-xs text-danger-600" title="{{ $docs->whereIn('status', ['failed', 'refused'])->map(fn ($d) => ($d['file_name'] ?? $d['type']).': '.($d['problem'] ?? ''))->implode(' | ') }}">· {{ $docs->whereIn('status', ['failed', 'refused'])->count() }} not taken</span>
                                        @endif
                                    @endif
                                </td>
                                <td class="whitespace-nowrap">
                                    @if ($this->seesDetails($h)){{ ($this->handOverDetailsAction)(['handOver' => $h->id]) }}@endif
                                    @if ($h->employee && $h->status === 'upcoming' && ! $h->returning && $h->offered_ctc !== null)
                                        {{ ($this->draftSalaryAction)(['handOver' => $h->id]) }}
                                    @endif
                                    @if ($docs->where('status', 'failed')->isNotEmpty())
                                        {{ ($this->retryDocumentsAction)(['handOver' => $h->id]) }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>

    <x-filament::section heading="Webhook deliveries" collapsible>
        @php $deliveries = $this->deliveries(); @endphp
        @if ($deliveries->isEmpty())
            <p class="text-sm text-gray-500">None yet.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-gray-500">
                        <tr><th class="py-2 pe-4">Delivery id</th><th class="pe-4">Event</th><th class="pe-4">Attempts</th><th class="pe-4">Last response</th><th class="pe-4">Status</th><th></th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                        @foreach ($deliveries as $d)
                            <tr wire:key="wd-{{ $d->id }}">
                                <td class="py-2 pe-4"><code class="text-xs">{{ $d->event_id }}</code></td>
                                <td class="pe-4">{{ $d->event }}</td>
                                <td class="pe-4">{{ $d->attempts }}</td>
                                <td class="pe-4">{{ $d->response_code ? 'HTTP '.$d->response_code : ($d->attempts > 0 ? 'No response' : '—') }}</td>
                                <td class="pe-4">
                                    {{ \App\Domain\Enterprise\Models\WebhookDelivery::STATUSES[$d->status] ?? $d->status }}
                                    @if ($this->waitsBehind($d))<span class="text-xs text-gray-500">· waits for an earlier one</span>@endif
                                </td>
                                <td>@if ($d->isFailed() || ($d->status === 'pending' && $d->attempts > 0)){{ ($this->retryDeliveryAction)(['delivery' => $d->id]) }}@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>
