@php
    /** @var list<array{key: string, title: string, note: ?string, rows: list<array<string, string>>}> $sections */
@endphp
{{-- RMS integration, contract 1.3: everything a recruitment system handed over about a joiner (RecruitmentDetails). --}}
<div class="grid gap-4">
    @foreach ($sections as $section)
        <x-pos.section :title="$section['title']" :sub="$section['note']" data-section="{{ $section['key'] }}">
            <div class="divide-y divide-gray-100 dark:divide-white/5">
                @foreach ($section['rows'] as $row)
                    <dl class="grid grid-cols-2 gap-3 py-2 sm:grid-cols-5">
                        @foreach ($row as $label => $value)
                            <div>
                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                                <dd class="text-sm break-words">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endforeach
            </div>
        </x-pos.section>
    @endforeach
</div>
