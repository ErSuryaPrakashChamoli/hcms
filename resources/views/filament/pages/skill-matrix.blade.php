<x-filament-panels::page>
    <x-filament::section>
        <div class="grid gap-3 text-sm md:grid-cols-4">
            @foreach ($this->getFilterOptions() as $property => $options)
                <label class="flex flex-col gap-1">{{ ['unit' => 'Organisation unit', 'role' => 'Role', 'skill' => 'Skill'][$property] }}
                    <select wire:model.live="{{ $property }}" class="rounded border-gray-300 dark:border-gray-600 dark:bg-gray-800">
                        <option value="">All</option>
                        @foreach ($options as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach
                    </select>
                </label>
            @endforeach
            <label class="flex items-center gap-2 self-end pb-2"><input type="checkbox" wire:model.live="gapsOnly" class="rounded border-gray-300 dark:border-gray-600"> Only people with gaps</label>
        </div>
    </x-filament::section>

    @php($m = $this->getMatrix())
    @php($tone = [
        'met' => 'bg-success-100 text-success-800 dark:bg-success-500/20 dark:text-success-200',
        'minor' => 'bg-warning-100 text-warning-800 dark:bg-warning-500/20 dark:text-warning-200',
        'major' => 'bg-danger-100 text-danger-800 dark:bg-danger-500/20 dark:text-danger-200',
        'missing' => 'bg-danger-50 text-danger-700 dark:bg-danger-500/10 dark:text-danger-300',
        'not_comparable' => 'bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300',
        'not_required' => 'text-gray-500',
        'none' => 'text-gray-400',
    ])
    <x-filament::section :heading="$m['scope'] === 'team' ? 'My team' : 'People in my scope'">
        <div class="mb-3 flex flex-wrap gap-3 text-xs">
            @foreach (['met', 'minor', 'major', 'missing', 'not_comparable'] as $state)
                <span class="rounded px-2 py-0.5 {{ $tone[$state] }}">{{ \App\Domain\Career\Services\SkillMatrix::STATES[$state] }}</span>
            @endforeach
        </div>
        @if ($m['rows'] === [] || $m['skills'] === [])
            <p class="text-sm text-gray-500">{{ $m['rows'] === [] ? 'No people match.' : 'No role requirements for these people.' }}</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead>
                        <tr class="text-left text-gray-500">
                            <th class="py-1 pr-3">Employee</th><th class="pr-3">Role</th>
                            @foreach ($m['skills'] as $s)<th class="px-2 text-center font-medium" title="{{ $s['met'] }} meet · {{ $s['gaps'] }} with a gap">{{ $s['name'] }}</th>@endforeach
                            <th class="px-2 text-center">Gaps</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($m['rows'] as $row)
                            <tr class="border-t border-gray-200 dark:border-gray-700">
                                <td class="py-1 pr-3">{{ $row['name'] }} <span class="text-gray-500">{{ $row['code'] }}</span></td>
                                <td class="pr-3">{{ $row['designation'] ?? '—' }}</td>
                                @foreach ($m['skills'] as $s)
                                    @php($c = $row['cells'][$s['id']])
                                    <td class="px-1 py-1 text-center">
                                        <span class="inline-block min-w-14 rounded px-2 py-0.5 {{ $tone[$c['state']] }}"
                                              title="{{ \App\Domain\Career\Services\SkillMatrix::STATES[$c['state']] }}{{ $c['required'] !== null ? ' · required '.($c['required_label'] ?? $c['required']) : '' }}{{ $c['current'] !== null ? ' · current '.($c['label'] ?? $c['current']).' ('.$c['basis'].')' : '' }}">
                                            {{ $c['current'] !== null ? rtrim(rtrim(\App\Support\Money\IndianNumber::format($c['current'], 1), '0'), '.') : '–' }}{{ $c['required'] !== null ? ' / '.rtrim(rtrim(\App\Support\Money\IndianNumber::format($c['required'], 1), '0'), '.') : '' }}
                                        </span>
                                    </td>
                                @endforeach
                                <td class="px-2 text-center">{{ $row['gaps'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($m['truncated'])<p class="mt-2 text-sm text-gray-500">First {{ \App\Domain\Career\Services\SkillMatrix::MAX_PEOPLE }} people; narrow the filters.</p>@endif
        @endif
    </x-filament::section>
</x-filament-panels::page>
