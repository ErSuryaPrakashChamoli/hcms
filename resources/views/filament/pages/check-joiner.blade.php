<x-filament-panels::page>
    {{-- Owner, 2026-12-19: HR checks and corrects what recruitment handed over before the person can join (CheckJoiner, JoinerChecks). --}}
    @php
        $sections = collect($this->sections());
        $open = $sections->whereIn('state', ['open', 'changed']);
        $confirmable = $open->whereNull('refusal')->whereNotNull('fingerprint')->pluck('fingerprint', 'key');
        $documents = $this->viewing === null ? collect() : $this->documents();
        $viewed = $documents->firstWhere('id', $this->viewing);
        $badges = ['checked' => ['Checked', 'success'], 'changed' => ['Changed since it was checked', 'warning'], 'open' => ['To check', 'warning'], 'empty' => ['Nothing recorded', 'gray']];
    @endphp

    {{-- Owner, 2026-12-30: the open document stays in sight beside the details (above them on a narrow screen). --}}
    <div @class(['pos-beside', 'is-open' => $viewed])>
        <div class="pos-beside-main">
            <x-filament::section>
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <p class="text-sm" data-progress>
                        @if ($open->isEmpty())
                            Everything is checked. They can be marked as joined on the day.
                        @else
                            {{ $open->count() }} to check: {{ $open->pluck('label')->implode(', ') }}.
                        @endif
                    </p>
                    @if ($confirmable->count() > 1)
                        {{ ($this->confirmChecksAction)(['seen' => $confirmable->all()]) }}
                    @endif
                </div>
            </x-filament::section>

            @foreach ($sections as $section)
                @php([$stateLabel, $stateColor] = $badges[$section['state']])
                <x-pos.section :title="$section['label']" data-section="{{ $section['key'] }}" wire:key="check-{{ $section['key'] }}">
                    <x-slot:actions>
                        <div class="flex flex-wrap items-center gap-2">
                            @if ($section['key'] === 'documents')
                                <x-filament::badge :color="$stateColor">{{ $section['pending'] > 0 ? $section['pending'].' to verify' : 'Nothing to verify' }}</x-filament::badge>
                            @else
                                <x-filament::badge :color="$stateColor">{{ $stateLabel }}</x-filament::badge>
                                @if (in_array($section['key'], ['employment', 'personal', 'statutory'], true))
                                    {{ ($this->correctAction)(['section' => $section['key']]) }}
                                @else
                                    {{ ($this->addEntryAction)(['section' => $section['key']]) }}
                                @endif
                                @if ($section['refusal'] === null && in_array($section['state'], ['open', 'changed'], true))
                                    {{ ($this->confirmChecksAction)(['seen' => [$section['key'] => $section['fingerprint']]]) }}
                                @endif
                            @endif
                        </div>
                    </x-slot:actions>

                    @if ($section['by'])
                        <p class="text-xs text-gray-500 dark:text-gray-400">Checked by {{ $section['by'] }}</p>
                    @endif
                    @if ($section['refusal'] !== null && in_array($section['state'], ['open', 'changed'], true))
                        <p class="text-xs text-warning-600 dark:text-warning-400">{{ $section['refusal'] }}</p>
                    @endif

                    @if ($section['key'] === 'documents')
                        @if ($this->showsDocuments())
                            @if ($notReceived = $this->notReceived())
                                <div class="mb-3 rounded-lg border border-warning-300 p-3 text-sm dark:border-warning-600" data-documents-not-received>
                                    <div class="flex flex-wrap items-center justify-between gap-2">
                                        <p class="font-medium text-warning-700 dark:text-warning-400">Sent by recruitment, but not on file here</p>
                                        {{ $this->fetchDocumentsAction }}
                                    </div>
                                    <ul class="mt-2 list-disc ps-5">
                                        @foreach ($notReceived as $missing)
                                            <li>{{ $missing['document'] }}: {{ $missing['problem'] }}</li>
                                        @endforeach
                                    </ul>
                                    <p class="mt-2 text-xs text-gray-600 dark:text-gray-400">If fetching again does not help, ask recruitment to send the documents again.</p>
                                </div>
                            @endif
                            @livewire(\App\Filament\Resources\Employees\RelationManagers\DocumentsRelationManager::class, ['ownerRecord' => $this->joiner(), 'pageClass' => \App\Filament\Resources\Employees\Pages\EditEmployee::class, 'beside' => true], key('check-documents'))
                        @else
                            <p class="text-sm">Someone who may open documents verifies these.</p>
                        @endif
                    @else
                        <div class="divide-y divide-gray-100 dark:divide-white/5">
                            @foreach ($section['rows'] as $row)
                                <div class="flex flex-wrap items-start gap-3 py-2" wire:key="check-{{ $section['key'] }}-{{ $row['id'] ?? 'one' }}">
                                    <dl class="grid flex-1 grid-cols-2 gap-3 sm:grid-cols-5">
                                        @foreach ($row['values'] as $label => $value)
                                            <div>
                                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                                                <dd class="text-sm break-words">{{ $value }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                    @if ($row['id'] !== null)
                                        <div class="flex items-center gap-2">
                                            {{ ($this->correctAction)(['section' => $section['key'], 'id' => $row['id']]) }}
                                            {{ ($this->removeEntryAction)(['section' => $section['key'], 'id' => $row['id']]) }}
                                        </div>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @endif
                </x-pos.section>
            @endforeach

            @if ($pay = $this->offeredPay())
                <x-pos.section :title="$pay['title']" :sub="$pay['note']" data-section="pay">
                    <dl class="grid grid-cols-2 gap-3 py-2 sm:grid-cols-5">
                        @foreach ($pay['rows'][0] as $label => $value)
                            <div>
                                <dt class="text-xs text-gray-500 dark:text-gray-400">{{ $label }}</dt>
                                <dd class="text-sm break-words">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-pos.section>
            @endif
        </div>

        @if ($viewed)
            @include('filament.pages.check-joiner-document', ['documents' => $documents, 'viewed' => $viewed])
        @endif
    </div>
</x-filament-panels::page>
