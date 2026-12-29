<x-filament-widgets::widget>
    {{-- HROne parity PO-4: the run cockpit and what its pay can be corrected with. Steps and counters, step tables with CSV, reminders, activity. --}}
    @if ($run === null)
        <x-filament::section heading="Run cockpit">
            <p class="text-sm text-gray-500">Not available.</p>
        </x-filament::section>
    @else
        <x-filament::section heading="Run cockpit">
            <div class="pos-step-cards" role="list" aria-label="Payroll steps">
                @foreach ($steps as $i => $step)
                    <div role="listitem" class="pos-step-card" data-step="{{ $step['key'] }}" data-state="{{ $step['state'] }}">
                        <div class="pos-step-card-head">
                            <span class="pos-step-rail-dot" aria-hidden="true">
                                @if ($step['state'] === 'done')<x-filament::icon icon="heroicon-m-check" class="pos-step-rail-check" />@else{{ $i + 1 }}@endif
                            </span>
                            <span class="pos-step-card-title">
                                <strong>{{ $step['label'] }}</strong>
                                <span>{{ $step['optional'] ? 'Optional' : 'Mandatory' }}</span>
                            </span>
                            <span class="pos-step-pill pos-step-tone" data-tone="{{ match ($step['state']) { 'done' => 'clear', 'current' => 'idle', default => 'na' } }}">
                                {{ match ($step['state']) { 'done' => 'Done', 'current' => 'Now', default => 'Next' } }}
                            </span>
                        </div>
                        <dl class="pos-step-card-counters">
                            @foreach ($step['counters'] as $counter)
                                <div>
                                    <dt>{{ $counter['label'] }}</dt>
                                    <dd aria-label="{{ $step['label'] }} · {{ $counter['label'] }}: {{ $counter['value'] ?? '—' }}">{{ $counter['value'] ?? '—' }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    </div>
                @endforeach
            </div>
        </x-filament::section>

        @if ($run->isEditable())
            <x-filament::section heading="Add or correct">
                @include('filament.payroll.corrections', ['run' => $run])
            </x-filament::section>
        @else
            @php
                $reopen = $run->status === 'approved' ? $this->reopenAction : $this->reopenMonthAction;
            @endphp
            @if ($reopen->isVisible())
                <x-pos.step-banner tone="pending" icon="heroicon-o-lock-open" title="Reopen to correct attendance, pay or deductions">
                    <x-slot:aside>{{ $reopen }}</x-slot:aside>
                </x-pos.step-banner>
            @endif
        @endif

        <x-filament::section heading="Step tables">
            @php
                $tableFacts = [
                'arrears' => 'Pending '.$counters['arrears_pending'].' · held '.$counters['arrears_held'].' · in this run '.$counters['arrears_in_run'].' · settled '.$counters['arrears_settled'].' · void '.$counters['arrears_void'],
                'overtime' => $counters['overtime_employees'].' employee(s) · '.rtrim(rtrim(number_format((float) $counters['overtime_hours'], 2, '.', ''), '0'), '.').' hour(s) · without an overtime component '.$counters['overtime_unpaid'],
                'inputs' => 'Variable pay '.$counters['variable_in_run'].' (approved, not in this run '.$counters['variable_waiting'].') · claims '.$counters['claims_in_run'].' ('.$counters['claims_waiting'].') · loan instalments '.$counters['loan_recoveries_in_run'].' · loan payouts '.$counters['loan_payouts_in_run'].' ('.$counters['loan_payouts_waiting'].') · encashments '.$counters['encashments_in_run'].' ('.$counters['encashments_waiting'].') · other inputs '.$counters['other_inputs_in_run'].' · adjustments approved '.$counters['adjustments_approved'].', waiting '.$counters['adjustments_waiting'],
                'holds' => 'Held '.$counters['holds_held'].' · released '.$counters['holds_released'],
                'entries' => 'Calculated '.$counters['calculated'].' · checked '.$counters['reviewed'].' · exceptions '.$counters['exceptions'].' · warnings '.$counters['warnings'],
                ];
            @endphp
            <div class="pos-step-table-wrap" tabindex="0" role="region" aria-label="Step tables">
                <table class="pos-step-table">
                    <thead><tr><th>Table</th><th>Counters</th><th><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                        @foreach ($tables as $key => $label)
                            <tr data-table="{{ $key }}">
                                <td class="is-strong">{{ $label }}</td>
                                <td class="is-quiet">{{ $tableFacts[$key] }}</td>
                                <td class="is-end">
                                    <x-filament::button size="xs" color="gray" wire:click="toggleTable('{{ $key }}')" :aria-pressed="$openTable === $key ? 'true' : 'false'">{{ $openTable === $key ? 'Hide' : 'Open' }}</x-filament::button>
                                    <x-filament::button size="xs" color="gray" icon="heroicon-o-arrow-down-tray" wire:click="download('{{ $key }}')">CSV</x-filament::button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @if ($sources !== [])
                <p class="mt-2 text-xs text-gray-500">Inputs this run carries: {{ collect($sources)->map(fn ($s) => $s['label'].' '.$s['records'].' ('.$s['employees'].' employee(s))')->implode(' · ') }}</p>
            @endif

            @if ($open !== null)
                <div class="mt-3 rounded-lg border border-gray-200 p-3 dark:border-gray-700">
                    <p class="font-semibold">{{ $tables[$openTable] }} · {{ count($open['rows']) }}</p>
                    @if ($open['rows'] === [])
                        <p class="mt-2 text-sm text-gray-500">Nothing in this table for the run.</p>
                    @else
                        <div class="mt-2 overflow-x-auto" tabindex="0" role="region" aria-label="{{ $tables[$openTable] }}">
                            <table class="w-full text-sm">
                                <thead><tr class="text-left text-gray-500">@foreach ($open['columns'] as $heading)<th class="py-1 pe-3">{{ $heading }}</th>@endforeach</tr></thead>
                                <tbody>
                                    @foreach (array_slice($open['rows'], 0, $screenRows) as $row)
                                        <tr class="border-t border-gray-200 dark:border-gray-700">
                                            @foreach (array_keys($open['columns']) as $column)<td class="py-1 pe-3">{{ is_float($row[$column] ?? null) ? number_format($row[$column], 2) : ($row[$column] ?? '') }}</td>@endforeach
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                        @if (count($open['rows']) > $screenRows)<p class="mt-2 text-xs text-gray-500">Showing {{ $screenRows }} of {{ count($open['rows']) }}, all in the CSV.</p>@endif
                    @endif
                </div>
            @endif
        </x-filament::section>

        <div class="grid gap-4 md:grid-cols-2">
            <x-filament::section heading="Reminders" description="Across the companies you can access.">
                @if ($reminders === [])
                    <p class="text-sm text-gray-500">No reminder registers open for you.</p>
                @else
                    <ul class="space-y-1 text-sm" aria-label="Payroll reminders">
                        @foreach ($reminders as $reminder)
                            <li class="flex items-center justify-between gap-2" data-reminder="{{ $reminder['key'] }}">
                                <x-filament::link :href="$reminder['url']" size="sm">{{ $reminder['label'] }}</x-filament::link>
                                <span class="tabular-nums font-semibold {{ $reminder['count'] > 0 ? 'text-warning-600' : 'text-gray-500' }}" aria-label="{{ $reminder['label'] }}: {{ $reminder['count'] }}">{{ $reminder['count'] }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-filament::section>

            <x-filament::section heading="Run activity">
                @if ($activity === [])
                    <p class="text-sm text-gray-500">Nothing yet.</p>
                @else
                    <ul class="space-y-2 text-sm" aria-label="Run activity">
                        @foreach ($activity as $item)
                            <li>
                                <span class="font-medium">{{ $item['what'] }}</span>
                                <span class="block text-xs text-gray-500">{{ $item['when']->format('j M Y, H:i') }} · {{ $item['by'] }}{{ $item['detail'] ? ' · '.$item['detail'] : '' }}</span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-filament::section>
        </div>
    @endif
    <x-filament-actions::modals />
</x-filament-widgets::widget>
