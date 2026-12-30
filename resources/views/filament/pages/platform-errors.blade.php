<x-filament-panels::page>
    @php($rows = $this->errorRows())
    @php($tenants = $this->tenantNames($rows))
    @php($selected = $this->selectedError())
    <x-filament::section>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label class="text-sm">Status
                <select wire:model.live="status" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                    <option value="open">Open</option>
                    <option value="resolved">Resolved</option>
                    <option value="all">All</option>
                </select>
            </label>
            <label class="text-sm">Source
                <select wire:model.live="source" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                    <option value="">Any</option>
                    <option value="web">Web</option>
                    <option value="queue">Queue</option>
                    <option value="console">Console</option>
                </select>
            </label>
        </div>
    </x-filament::section>

    <x-filament::section heading="Errors" :description="$rows->count().', most recent first'">
        @if ($rows->isEmpty())
            <p class="text-sm text-gray-600 dark:text-gray-300">No errors.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <caption class="sr-only">Recorded errors</caption>
                    <thead>
                        <tr class="text-left text-gray-500">
                            <th scope="col" class="py-1 pe-4">Error</th><th scope="col" class="pe-4">Where</th><th scope="col" class="pe-4">Source</th>
                            <th scope="col" class="pe-4">Tenant</th><th scope="col" class="pe-4">Count</th><th scope="col" class="pe-4">First seen</th><th scope="col" class="pe-4">Last seen</th><th scope="col">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $e)
                            <tr @class(['border-t border-gray-100 align-top dark:border-gray-800', 'bg-primary-50 dark:bg-white/5' => $selected && $selected->id === $e->id])>
                                <td class="py-1 pe-4">
                                    <button type="button" class="text-start text-primary-600 underline dark:text-primary-400" wire:click="$set('error', {{ $e->id }})">{{ $e->shortClass() }}</button>
                                    <div class="text-xs text-gray-600 dark:text-gray-300">{{ \Illuminate\Support\Str::limit($e->message, 140) }}</div>
                                </td>
                                <td class="pe-4 font-mono text-xs">{{ $e->file }}:{{ $e->line }}</td>
                                <td class="pe-4">{{ $e->last_source }}<div class="text-xs text-gray-500">{{ \Illuminate\Support\Str::limit((string) $e->last_context, 60) }}</div></td>
                                <td class="pe-4">{{ $e->last_tenant_id ? ($tenants[$e->last_tenant_id] ?? '#'.$e->last_tenant_id) : '—' }}</td>
                                <td class="pe-4">{{ \App\Support\Money\IndianNumber::format($e->occurrences) }}</td>
                                <td class="pe-4">{{ \App\Support\Tenancy\ViewerClock::at($e->first_seen_at)?->format('Y-m-d H:i') }}</td>
                                <td class="pe-4">{{ \App\Support\Tenancy\ViewerClock::at($e->last_seen_at)?->format('Y-m-d H:i') }}</td>
                                <td><x-filament::badge size="sm" :color="$e->status === 'open' ? 'danger' : 'success'">{{ ucfirst($e->status) }}</x-filament::badge></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($rows->count() >= $this->limit && $this->limit < 500)
                <div class="mt-2"><x-filament::button color="gray" size="sm" wire:click="showMore">Show more</x-filament::button></div>
            @endif
        @endif
    </x-filament::section>

    @if ($selected)
        <x-filament::section :heading="$selected->shortClass()">
            <dl class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[12rem_1fr]">
                <dt class="text-gray-500">Message</dt><dd class="break-words">{{ $selected->message }}</dd>
                <dt class="text-gray-500">Class</dt><dd class="font-mono text-xs">{{ $selected->exception_class }}</dd>
                <dt class="text-gray-500">Where</dt><dd class="font-mono text-xs">{{ $selected->file }}:{{ $selected->line }}</dd>
                <dt class="text-gray-500">Count</dt><dd>{{ \App\Support\Money\IndianNumber::format($selected->occurrences) }}</dd>
                <dt class="text-gray-500">First / last seen</dt><dd>{{ \App\Support\Tenancy\ViewerClock::at($selected->first_seen_at)?->format('Y-m-d H:i:s') }} · {{ \App\Support\Tenancy\ViewerClock::at($selected->last_seen_at)?->format('Y-m-d H:i:s') }}</dd>
                <dt class="text-gray-500">Environment</dt><dd>{{ $selected->environment }}</dd>
                <dt class="text-gray-500">Last source</dt><dd>{{ $selected->last_source }}{{ $selected->last_context ? ' · '.$selected->last_context : '' }}</dd>
                <dt class="text-gray-500">Last tenant</dt><dd>{{ $selected->last_tenant_id ? ($this->tenantNames([$selected])[$selected->last_tenant_id] ?? '#'.$selected->last_tenant_id) : '—' }}</dd>
                <dt class="text-gray-500">Status</dt><dd>{{ ucfirst($selected->status) }}{{ $selected->resolved_at ? ' · '.\App\Support\Tenancy\ViewerClock::at($selected->resolved_at)?->format('Y-m-d H:i').($selected->resolver ? ' by '.$selected->resolver->name : '') : '' }}</dd>
                @foreach (collect($selected->sample ?? [])->except(['trace', 'previous', 'environment'])->filter(fn ($v) => $v !== null && $v !== '') as $key => $value)
                    <dt class="text-gray-500">{{ ucfirst(str_replace('_', ' ', $key)) }}</dt><dd class="break-all font-mono text-xs">{{ is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_SLASHES) }}</dd>
                @endforeach
            </dl>
            @if (! empty($selected->sample['previous']))
                <h3 class="mt-3 text-sm font-medium">Caused by</h3>
                <ul class="font-mono text-xs">@foreach ($selected->sample['previous'] as $previous)<li>{{ $previous }}</li>@endforeach</ul>
            @endif
            @if (! empty($selected->sample['trace']))
                <h3 class="mt-3 text-sm font-medium">Application frames</h3>
                <ol class="font-mono text-xs">@foreach ($selected->sample['trace'] as $frame)<li>{{ $frame }}</li>@endforeach</ol>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
