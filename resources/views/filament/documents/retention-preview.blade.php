{{-- Documents governance: what the document types' retention rules reach today (counts only, never document names). --}}
@php
    $th = 'px-3 py-2 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400';
    $td = 'px-3 py-2 align-top text-sm text-gray-700 dark:text-gray-200';
@endphp
<div class="space-y-4">
    <p class="pos-caption">{{ $enabled ? 'Applied daily.' : 'Off: Setup → Core HR → Apply document retention rules daily.' }}</p>
    @if ($rows === [])
        <p class="pos-caption">No document type has a retention rule.</p>
    @else
        <div class="overflow-x-auto rounded-lg ring-1 ring-gray-950/5 dark:ring-white/10" tabindex="0" role="region" aria-label="Retention preview">
            <table class="min-w-full divide-y divide-gray-200 dark:divide-white/5">
                <thead>
                    <tr>
                        <th class="{{ $th }}">Document type</th><th class="{{ $th }}">Rule</th>
                        <th class="{{ $th }} text-right">Due today</th><th class="{{ $th }} text-right">On legal hold</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-white/5">
                    @foreach ($rows as $row)
                        <tr>
                            <td class="{{ $td }}">{{ $row['type']->name }}</td>
                            <td class="{{ $td }}">{{ $row['rule'] }}</td>
                            <td class="{{ $td }} text-right tabular-nums">{{ $row['due'] }}</td>
                            <td class="{{ $td }} text-right tabular-nums">{{ $row['held'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
