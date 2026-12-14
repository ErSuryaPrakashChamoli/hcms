<x-filament-panels::page>
    @php($applications = $this->applications())
    @php($applied = $this->appliedOpeningIds($applications))
    <x-filament::section heading="Open for you">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-gray-500"><th class="py-1">Opening</th><th>Role</th><th>Where</th><th>Closes</th><th></th></tr></thead>
            <tbody>
                @forelse ($this->openings() as $o)
                    <tr class="border-t border-gray-200 align-top dark:border-gray-700">
                        <td class="py-2">
                            <div class="font-medium">{{ $o->title }}</div>
                            @if (filled($o->description))<div class="whitespace-pre-line text-gray-500">{{ \Illuminate\Support\Str::limit($o->description, 400) }}</div>@endif
                        </td>
                        <td class="py-2">{{ $o->designation?->name }}</td>
                        <td class="py-2">{{ collect([$o->department?->name, $o->location?->name, $o->company?->name])->filter()->implode(' · ') ?: '—' }}</td>
                        <td class="py-2">{{ $o->closes_on?->toDateString() }}</td>
                        <td class="py-2 text-right">
                            @if (in_array($o->id, $applied, true))
                                <x-filament::badge size="sm" color="success">Applied</x-filament::badge>
                            @else
                                {{ ($this->applyForAction)(['opening' => $o->id]) }}
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="py-2 text-gray-500">No openings for you right now.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-filament::section>

    <x-filament::section heading="My applications">
        <table class="w-full text-sm">
            <thead><tr class="text-left text-gray-500"><th class="py-1">Opening</th><th>Applied</th><th>Status</th><th></th></tr></thead>
            <tbody>
                @forelse ($applications as $a)
                    <tr class="border-t border-gray-200 dark:border-gray-700">
                        <td class="py-2">{{ $a->opening?->title }}</td>
                        <td class="py-2">{{ $a->applied_at?->toDateString() }}</td>
                        <td class="py-2">
                            <x-filament::badge size="sm" :color="match ($a->status) { 'selected' => 'success', 'rejected' => 'danger', 'shortlisted', 'interview' => 'info', default => 'gray' }">{{ \App\Domain\Career\Models\InternalApplication::STATUSES[$a->status] ?? $a->status }}</x-filament::badge>
                            @if ($a->status === 'rejected' && filled($a->status_note))<div class="text-gray-500">{{ $a->status_note }}</div>@endif
                        </td>
                        <td class="py-2 text-right">
                            @if ($a->isLive() && $a->transfer_request_id === null){{ ($this->withdrawApplicationAction)(['application' => $a->id]) }}@endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="4" class="py-2 text-gray-500">No applications yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </x-filament::section>
</x-filament-panels::page>
