<x-filament-panels::page>
    {{-- A manager's monthly team attendance register (TeamAttendanceRegister): codes as on the attendance calendar. --}}
    @php($r = $this->register())
    @php($totals = \App\Domain\Attendance\Services\TeamAttendanceRegister::TOTALS)
    @php($number = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.'))

    <div class="flex flex-wrap items-end justify-between gap-4">
        <label class="text-sm">
            <span class="text-gray-500">Month</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="month">
                    @foreach ($this->monthOptions() as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <div class="text-xs text-gray-500">
            @foreach (\App\Filament\Pages\AttendanceCalendar::CODES as $status => $code)
                <span class="whitespace-nowrap">{{ $code }} {{ config("humiq.attendance.statuses.{$status}", str_replace('_', ' ', $status)) }}</span>@if (! $loop->last) · @endif
            @endforeach
        </div>
    </div>

    @if ($r['rows'] === [])
        <x-filament::section compact>
            <div class="text-sm text-gray-500">No one reports to you.</div>
        </x-filament::section>
    @else
        <div class="overflow-x-auto rounded-xl border border-gray-200 bg-white dark:border-white/10 dark:bg-gray-900" data-team-register>
            <table class="min-w-full text-xs">
                <thead>
                    <tr class="border-b border-gray-200 dark:border-white/10">
                        <th class="sticky left-0 bg-white px-3 py-2 text-left font-medium dark:bg-gray-900">Employee</th>
                        @foreach ($r['days'] as $day)
                            <th class="px-1 py-2 text-center font-medium {{ in_array($day['weekday'], ['Sat', 'Sun'], true) ? 'text-gray-400' : '' }}">{{ $day['day'] }}<div class="font-normal text-gray-400">{{ substr($day['weekday'], 0, 2) }}</div></th>
                        @endforeach
                        @foreach ($totals as $label)
                            <th class="px-2 py-2 text-right font-medium whitespace-nowrap">{{ $label }}</th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($r['rows'] as $row)
                        <tr class="border-b border-gray-100 last:border-0 dark:border-white/5">
                            <td class="sticky left-0 bg-white px-3 py-1.5 whitespace-nowrap dark:bg-gray-900"><span class="font-medium">{{ $row['name'] }}</span> <span class="text-gray-500">{{ $row['code'] }}</span></td>
                            @foreach ($row['cells'] as $code)
                                <td class="px-1 py-1.5 text-center tabular-nums {{ in_array($code, ['A', 'LWP', 'MP', '–'], true) ? 'text-danger-600' : '' }}">{{ $code }}</td>
                            @endforeach
                            @foreach (array_keys($totals) as $key)
                                <td class="px-2 py-1.5 text-right tabular-nums">{{ $number($row['totals'][$key]) }}</td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</x-filament-panels::page>
