<x-filament-panels::page>
    <div class="pos-toolbar"><x-pos.data-import-tabs current="recent" /></div>
    <p class="text-sm text-gray-500">Every upload of the last twelve months that you may work on, one month at a time, from every module. Open an upload to work on it, or download the file as uploaded and its result file. Start a new one from Import. While a file is being checked or imported its status shows the step it is on and updates by itself; Refresh reads it again at once.</p>
    {{ $this->table }}
</x-filament-panels::page>
