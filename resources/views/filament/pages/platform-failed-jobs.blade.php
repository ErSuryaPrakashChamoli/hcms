<x-filament-panels::page>
    @php($jobs = $this->jobs())
    @php($selectedJob = $this->selectedJob())
    <x-filament::section>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <label class="text-sm">Queue
                <select wire:model.live="queue" class="mt-1 block w-full rounded-lg border-gray-300 text-sm dark:border-white/10 dark:bg-white/5">
                    <option value="">Any</option>
                    @foreach ($this->queueOptions() as $name)<option value="{{ $name }}">{{ $name }}</option>@endforeach
                </select>
            </label>
        </div>
    </x-filament::section>

    <x-filament::section heading="Failed jobs" :description="count($jobs).', newest first'">
        @if ($jobs === [])
            <p class="text-sm text-gray-600 dark:text-gray-300">No failed jobs.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <caption class="sr-only">Failed queue jobs</caption>
                    <thead>
                        <tr class="text-left text-gray-500">
                            <th scope="col" class="py-1 pe-2"><span class="sr-only">Select</span></th><th scope="col" class="pe-4">Job</th><th scope="col" class="pe-4">Queue</th>
                            <th scope="col" class="pe-4">Tenant</th><th scope="col" class="pe-4">Failed at</th><th scope="col">Exception</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($jobs as $row)
                            <tr wire:key="failed-{{ $row['uuid'] }}" @class(['border-t border-gray-100 align-top dark:border-gray-800', 'bg-primary-50 dark:bg-white/5' => $this->job === $row['uuid']])>
                                <td class="py-1 pe-2"><input type="checkbox" wire:model.live="selected" value="{{ $row['uuid'] }}" aria-label="Select {{ $row['job'] }}" class="rounded border-gray-300 dark:border-white/10"></td>
                                <td class="pe-4"><button type="button" class="text-start text-primary-600 underline dark:text-primary-400" wire:click="$set('job', '{{ $row['uuid'] }}')">{{ $row['job'] }}</button></td>
                                <td class="pe-4">{{ $row['queue'] }}<div class="text-xs text-gray-500">{{ $row['connection'] }}</div></td>
                                <td class="pe-4">{{ $row['tenant'] ?? ($row['tenant_id'] ? '#'.$row['tenant_id'] : '—') }}</td>
                                <td class="pe-4">{{ $row['failed_at'] }}</td>
                                <td class="text-gray-600 dark:text-gray-300">{{ \Illuminate\Support\Str::limit($row['exception'], 160) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if (count($jobs) >= $this->limit && $this->limit < 500)
                <div class="mt-2"><x-filament::button color="gray" size="sm" wire:click="showMore">Show more</x-filament::button></div>
            @endif
        @endif
    </x-filament::section>

    @if ($selectedJob)
        <x-filament::section :heading="$selectedJob['job']">
            <dl class="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[12rem_1fr]">
                <dt class="text-gray-500">Job</dt><dd class="font-mono text-xs">{{ $selectedJob['job_class'] }}</dd>
                <dt class="text-gray-500">Id</dt><dd class="font-mono text-xs">{{ $selectedJob['uuid'] }}</dd>
                <dt class="text-gray-500">Connection / queue</dt><dd>{{ $selectedJob['connection'] }} · {{ $selectedJob['queue'] }}</dd>
                <dt class="text-gray-500">Tenant</dt><dd>{{ $selectedJob['tenant'] ?? ($selectedJob['tenant_id'] ? '#'.$selectedJob['tenant_id'] : '—') }}</dd>
                <dt class="text-gray-500">Failed at</dt><dd>{{ $selectedJob['failed_at'] }}</dd>
                <dt class="text-gray-500">Exception</dt><dd class="break-words">{{ $selectedJob['exception'] }}</dd>
            </dl>
            <h3 class="mt-3 text-sm font-medium">Payload (redacted)</h3>
            <pre class="mt-1 overflow-x-auto whitespace-pre-wrap break-all rounded-lg bg-gray-50 p-2 font-mono text-xs dark:bg-white/5">{{ json_encode($selectedJob['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) }}</pre>
            @if ($selectedJob['trace'] !== [])
                <h3 class="mt-3 text-sm font-medium">Trace</h3>
                <ol class="font-mono text-xs">@foreach ($selectedJob['trace'] as $frame)<li>{{ $frame }}</li>@endforeach</ol>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
