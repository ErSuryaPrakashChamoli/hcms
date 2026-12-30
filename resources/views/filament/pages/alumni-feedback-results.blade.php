<x-filament-panels::page>
    {{-- Alumni feedback results (AlumniFeedbackAnalytics): ended quarters only, nothing under k answers, texts only from text_k. --}}
    @php($r = $this->results())

    <div class="flex flex-wrap items-end justify-between gap-4">
        <label class="text-sm">
            <span class="text-gray-500">Quarter</span>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="period">
                    @foreach ($this->periods() as $p)
                        <option value="{{ $p['key'] }}">{{ $p['label'] }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    </div>

    @if ($r['suppressed'])
        <x-filament::section compact>
            <div class="text-sm text-gray-500" data-alumni-feedback-suppressed>Fewer than {{ $r['k'] }} responses.</div>
        </x-filament::section>
    @else
        <x-filament::section heading="Overall rating" compact>
            <div class="flex flex-wrap items-baseline gap-6 text-sm">
                <div><span class="text-2xl font-semibold text-gray-950 dark:text-white" data-alumni-feedback-average>{{ \App\Support\Money\IndianNumber::format($r['average'], 1) }}</span><span class="text-gray-500"> / 5</span></div>
                <div class="text-gray-500">{{ $r['responses'] }} responses</div>
            </div>
            <table class="mt-3 text-sm">
                @foreach ($r['distribution'] as $score => $count)
                    <tr><td class="pr-4 text-gray-500">{{ $score }}</td><td class="tabular-nums">{{ $count }}</td></tr>
                @endforeach
            </table>
        </x-filament::section>

        @foreach ($r['questions'] as $q)
            <x-filament::section :heading="$q['title']" compact>
                @if ($q['answered'] === null)
                    <div class="text-sm text-gray-500">Fewer than {{ $r['k'] }} answers.</div>
                @elseif ($q['average'] !== null)
                    <div class="text-sm"><span class="font-semibold">{{ \App\Support\Money\IndianNumber::format($q['average'], 1) }}</span>@isset($q['scale_max'])<span class="text-gray-500"> / {{ $q['scale_max'] }}</span>@endisset<span class="text-gray-500"> · {{ $q['answered'] }} answers</span></div>
                @elseif ($q['counts'] !== null)
                    <table class="text-sm">
                        @foreach ($q['counts'] as $label => $count)
                            <tr><td class="pr-4">{{ $label }}</td><td class="tabular-nums">{{ $count }}</td></tr>
                        @endforeach
                    </table>
                @elseif ($q['texts'] !== null)
                    <ul class="space-y-1 text-sm">
                        @foreach ($q['texts'] as $text)
                            <li>{{ $text }}</li>
                        @endforeach
                    </ul>
                @else
                    <div class="text-sm text-gray-500">{{ $q['answered'] }} answers.</div>
                @endif
            </x-filament::section>
        @endforeach

        <x-filament::section heading="Comments" compact>
            @if ($r['comments'] === null)
                <div class="text-sm text-gray-500">Shown from {{ $r['text_k'] }} comments.</div>
            @else
                <ul class="space-y-1 text-sm" data-alumni-feedback-comments>
                    @foreach ($r['comments'] as $comment)
                        <li>{{ $comment }}</li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>
