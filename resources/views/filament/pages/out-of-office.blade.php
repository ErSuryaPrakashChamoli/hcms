<x-filament-panels::page>
    @if ($this->switchedOn())
        <p class="text-sm text-gray-500">The colleague you name sees and decides your waiting requests for you.</p>
    @else
        <p class="text-sm text-gray-500">Delegation is off in Setup → Automation → Inbox actions.</p>
    @endif
    {{ $this->table }}
</x-filament-panels::page>
