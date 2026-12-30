<x-filament-widgets::widget>
    {{-- The records of a run, under its employees: why pay moved, step tables with CSV, reminders, activity (RunRecords). --}}
    @if ($run !== null)
        <div class="pos-run">
            @if ($story !== null)
                <section class="pos-run-stage" aria-label="The month against the last one">
                    @include('filament.payroll.run-change', ['label' => $run->period->label()])
                </section>
            @endif

            <section class="pos-run-stage" aria-labelledby="pos-run-tables">
                <h2 class="pos-run-stage-title" id="pos-run-tables">Step tables</h2>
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
                    <p class="pos-step-note">Inputs this run carries: {{ collect($sources)->map(fn ($s) => $s['label'].' '.$s['records'].' ('.$s['employees'].' employee(s))')->implode(' · ') }}</p>
                @endif

                @if ($open !== null)
                    <div class="pos-step-group">
                        <h3 class="pos-step-subhead">{{ $tables[$openTable] }} <span>{{ count($open['rows']) }}</span></h3>
                        @if ($open['rows'] === [])
                            <p class="pos-step-note">Nothing in this table for the run.</p>
                        @else
                            <div class="pos-step-table-wrap" tabindex="0" role="region" aria-label="{{ $tables[$openTable] }}">
                                <table class="pos-step-table">
                                    <thead><tr>@foreach ($open['columns'] as $heading)<th>{{ $heading }}</th>@endforeach</tr></thead>
                                    <tbody>
                                        @foreach (array_slice($open['rows'], 0, $screenRows) as $row)
                                            <tr>
                                                @foreach (array_keys($open['columns']) as $column)<td>{{ is_float($row[$column] ?? null) ? \App\Support\Money\IndianNumber::format($row[$column], 2) : ($row[$column] ?? '') }}</td>@endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            @if (count($open['rows']) > $screenRows)<p class="pos-step-note">Showing {{ $screenRows }} of {{ count($open['rows']) }}, all in the CSV.</p>@endif
                        @endif
                    </div>
                @endif
            </section>

            <div class="pos-run-cols">
                <section class="pos-run-stage" aria-labelledby="pos-run-activity">
                    <h2 class="pos-run-stage-title" id="pos-run-activity">Run activity</h2>
                    @if ($activity === [])
                        <p class="pos-step-note">Nothing yet.</p>
                    @else
                        <ol class="pos-run-log" aria-label="Run activity">
                            @foreach ($activity as $item)
                                <li><strong>{{ $item['what'] }}</strong><span>{{ $item['when']->format('j M Y, H:i') }} · {{ $item['by'] }}{{ $item['detail'] ? ' · '.$item['detail'] : '' }}</span></li>
                            @endforeach
                        </ol>
                    @endif
                </section>
                <section class="pos-run-stage" aria-labelledby="pos-run-reminders">
                    <h2 class="pos-run-stage-title" id="pos-run-reminders">Reminders<small>All your companies</small></h2>
                    @if ($reminders === [])
                        <p class="pos-step-note">No reminder registers open for you.</p>
                    @else
                        <ul class="pos-run-reminders" aria-label="Payroll reminders">
                            @foreach ($reminders as $reminder)
                                <li data-reminder="{{ $reminder['key'] }}" @if ($reminder['count'] > 0) data-waiting @endif><a href="{{ $reminder['url'] }}">{{ $reminder['label'] }}</a><strong aria-label="{{ $reminder['label'] }}: {{ $reminder['count'] }}">{{ $reminder['count'] }}</strong></li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            </div>
        </div>
    @endif
</x-filament-widgets::widget>
