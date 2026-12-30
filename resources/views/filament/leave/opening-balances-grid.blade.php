{{-- "Set opening balances": employees down, leave types across (OpeningBalanceAction::grid). The top row fills a column. --}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div
        class="pos-obg"
        wire:key="obg-{{ md5(implode(',', array_column($employees, 'key')).$total) }}"
        x-data="{
            state: $wire.$entangle('{{ $getStatePath() }}'),
            find: '',
            cell(row, type) { return this.state?.[row]?.[type] ?? '' },
            put(row, type, value) {
                const next = { ...(Array.isArray(this.state) || ! this.state ? {} : this.state) }
                const rows = row === 'all' ? ['all', ...@js(array_column($employees, 'key'))] : [row]
                rows.forEach((key) => { next[key] = { ...(next[key] ?? {}), [type]: value } })
                this.state = next
            },
            shows(text) { return this.find.trim() === '' || text.includes(this.find.trim().toLowerCase()) },
        }"
    >
        @if ($total === 0)
            <p class="pos-fmt-lead">Nobody matches: go back and change who it is for.</p>
        @else
            @if ($total > $limit)
                <p class="pos-fmt-lead">{{ \App\Support\Money\IndianNumber::format($total) }} employees: one balance for everyone. For a balance each, choose a company or department, or use Upload → Opening leave balance upload.</p>
            @elseif ($total > 10)
                <input type="search" class="pos-obg-find" x-model="find" placeholder="Find an employee" aria-label="Find an employee" />
            @endif
            <div class="pos-obg-scroll" tabindex="0" role="region" aria-label="Opening balances">
                <table class="pos-obg-table">
                    <thead>
                        <tr><th scope="col">Employee</th>@foreach ($types as $type)<th scope="col">{{ $type['label'] }}</th>@endforeach</tr>
                        <tr class="pos-obg-all">
                            <th scope="row">Everyone</th>
                            @foreach ($types as $type)
                                <td><input type="text" inputmode="decimal" aria-label="Everyone, {{ $type['label'] }}" :value="cell('all', @js($type['key']))" x-on:input="put('all', @js($type['key']), $event.target.value)" /></td>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($employees as $employee)
                            <tr x-show="shows(@js(mb_strtolower($employee['name'].' '.$employee['code'])))">
                                <th scope="row">{{ $employee['name'] }} <small>{{ $employee['code'] }}</small></th>
                                @foreach ($types as $type)
                                    <td><input type="text" inputmode="decimal" aria-label="{{ $employee['name'] }}, {{ $type['label'] }}" :value="cell(@js($employee['key']), @js($type['key']))" x-on:input="put(@js($employee['key']), @js($type['key']), $event.target.value)" /></td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-dynamic-component>
