<x-filament-panels::page>
    {{-- HCM programme (pre-boarding access): the joiner's own page before joining day. --}}
    @php($joining = $this->joining())
    @php($requirements = $this->requirements())
    <x-filament::section>
        <div class="text-lg font-semibold">Welcome, {{ $joining['name'] }}</div>
        <dl class="mt-3 grid grid-cols-1 gap-x-6 gap-y-2 text-sm sm:grid-cols-2" data-joining>
            @foreach (['Joining on' => $joining['date'], 'Company' => $joining['company'], 'Location' => $joining['location'], 'Department' => $joining['department'], 'Designation' => $joining['designation'], 'Reporting to' => $joining['manager']] as $label => $value)
                @if (filled($value))
                    <div><dt class="text-gray-500">{{ $label }}</dt><dd class="font-medium">{{ $value }}</dd></div>
                @endif
            @endforeach
        </dl>
    </x-filament::section>

    @if ($requirements !== [])
        <x-filament::section heading="Before you join">
            <ul class="space-y-2 text-sm" data-requirements>
                @foreach ($requirements as $r)
                    <li class="flex items-start gap-2">
                        <x-filament::icon :icon="$r['met'] ? 'heroicon-o-check-circle' : 'heroicon-o-clock'" @class(['h-5 w-5 shrink-0', 'text-success-600' => $r['met'], 'text-warning-600' => ! $r['met']]) />
                        <span><span class="font-medium">{{ $r['label'] }}</span>@if (! $r['met'] && $r['detail']) <span class="text-gray-500">— {{ $r['detail'] }}</span>@endif</span>
                    </li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <x-filament::section heading="Documents">
        <div class="mb-3">{{ $this->uploadDocumentAction }}</div>
        @php($missing = $this->getMissingDocuments())
        @if ($missing->isNotEmpty())
            <p class="mb-3 text-sm text-warning-700" data-missing>Still needed: {{ $missing->pluck('name')->implode(', ') }}</p>
        @endif
        @php($documents = $this->getDocuments())
        @if ($documents->isEmpty())
            <p class="text-sm text-gray-500">No documents yet.</p>
        @else
            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/10">
                @foreach ($documents as $document)
                    <li class="flex items-center justify-between gap-3 py-2">
                        <span>{{ $document->type?->name ?? $document->title }}</span>
                        <span class="text-gray-500">{{ ucfirst(str_replace('_', ' ', (string) $document->status)) }}</span>
                    </li>
                @endforeach
            </ul>
        @endif
    </x-filament::section>

    @php($letters = $this->getLetters())
    @if ($letters->isNotEmpty())
        <x-filament::section heading="Letters">
            <ul class="divide-y divide-gray-100 text-sm dark:divide-white/10">
                @foreach ($letters as $letter)
                    <li class="flex items-center justify-between gap-3 py-2"><span>{{ $letter->number ?? ucfirst(str_replace('_', ' ', (string) $letter->type)) }}</span><span class="text-gray-500">{{ ucfirst(str_replace('_', ' ', (string) $letter->status)) }}</span></li>
                @endforeach
            </ul>
        </x-filament::section>
    @endif

    <div class="flex flex-wrap gap-3">
        <x-filament::button tag="a" :href="\App\Filament\Pages\MyProfile::getUrl()" color="gray" icon="heroicon-o-user">My profile</x-filament::button>
        @if (\App\Filament\Pages\TaskInbox::canAccess())
            <x-filament::button tag="a" :href="\App\Filament\Pages\TaskInbox::getUrl()" color="gray" icon="heroicon-o-check-badge">My tasks ({{ $this->openTasks() }})</x-filament::button>
        @endif
    </div>
</x-filament-panels::page>
