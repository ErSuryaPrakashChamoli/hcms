<x-filament-panels::page>
    {{-- An upload being followed shows only its own steps, in full (master-upload-flow). --}}
    @if ($this->upload === null)
        <div class="pos-toolbar">
            <x-pos.data-import-tabs current="import" />
            <x-pos.stepper class="ms-auto" :steps="\App\Filament\Pages\MasterImport::STEPS" :current="$this->step()" />
        </div>
    @endif

    @if ($this->workbook === null)
        {{-- Step 1: choose the workbook --}}
        <x-pos.section title="Master uploads" :count="count($this->workbooks())">
            @include('filament.imports.master-upload-cards', ['workbooks' => $this->workbooks()])
        </x-pos.section>
        @include('filament.imports.master-upload-history', ['uploads' => $this->previous()])
    @else
        @php($wb = $this->describe($this->workbook))
        <div class="pos-di" style="{{ $this->tone() }}">
            @if ($this->upload === null)
            <header class="pos-di-hero">
                <span class="pos-di-hero-icon" aria-hidden="true"><x-filament::icon :icon="$wb['icon']" class="size-6" /></span>
                <div class="pos-di-hero-body">
                    <span class="pos-di-eyebrow">Master upload</span>
                    <h2 class="pos-di-title">{{ $wb['label'] }}</h2>
                    <p class="pos-di-sub">{{ $wb['use'] }}</p>
                </div>
                <div class="pos-di-hero-side">
                    <span class="pos-di-chip" data-tone="tone"><x-filament::icon icon="heroicon-m-table-cells" class="size-4" />{{ count($wb['sheets']) }} worksheets</span>
                    <a class="pos-btn pos-btn-ghost pos-btn-sm" href="{{ \App\Filament\Pages\MasterImport::getUrl() }}" wire:navigate>Choose another</a>
                </div>
            </header>
            @endif

            @if ($this->upload === null)
                {{-- Step 2: template and upload. A workbook of this kind still being checked is pointed at first, so it is not uploaded twice. --}}
                @foreach ($this->inProgress() as $pending)
                    <div class="pos-di-note" data-tone="warning" wire:key="mu-pending-{{ $pending->id }}">
                        <x-filament::icon icon="heroicon-m-arrow-path" />
                        <span><strong>Still being checked:</strong> {{ $pending->original_name }}, uploaded at {{ $pending->created_at?->copy()->setTimezone(\App\Domain\Employment\Imports\Workbooks\CheckProgress::zone())->format('H:i') }}
                            ({{ \App\Domain\Employment\Imports\Workbooks\CheckProgress::line($pending) }}).
                            <a class="pos-link" href="{{ $this->urlFor($pending) }}" wire:navigate>See its live status</a> rather than uploading the same file again.</span>
                    </div>
                @endforeach
                <div class="pos-di-prep">
                    <form class="pos-di-card pos-di-drop" aria-labelledby="mu-upload-title" wire:submit="uploadAndCheck"
                        x-data="{ processing: false }" x-on:form-processing-started="processing = true" x-on:form-processing-finished="processing = false">
                        <div class="pos-di-card-head">
                            <span class="pos-di-step" aria-hidden="true">2</span>
                            <div>
                                <h3 class="pos-di-card-title" id="mu-upload-title">Upload your workbook</h3>
                            </div>
                        </div>
                        {{ $this->form }}
                        <div class="pos-di-actions">
                            <a class="pos-btn pos-btn-ghost" href="{{ \App\Filament\Pages\DataImport::getUrl() }}" wire:navigate>Back to Data import</a>
                            <div class="pos-di-actions-end">
                                <x-filament::button type="submit" size="lg" wire:target="uploadAndCheck" icon="heroicon-m-arrow-up-tray" x-bind:disabled="processing">
                                    <span x-show="! processing">Upload and check</span><span x-show="processing" x-cloak>Waiting for the upload…</span>
                                </x-filament::button>
                            </div>
                        </div>
                    </form>

                    <aside class="pos-di-card pos-di-kit" aria-labelledby="mu-kit-title">
                        <div>
                            <h3 class="pos-di-card-title" id="mu-kit-title">Start from the template</h3>
                        </div>
                        <button type="button" class="pos-di-get" data-kind="format" wire:click="downloadTemplate">
                            <span class="pos-di-get-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-document-text" class="size-5" /></span>
                            <span class="pos-di-get-body"><span class="pos-di-get-label">Download template</span></span>
                            <x-filament::icon icon="heroicon-m-arrow-down-tray" class="pos-di-get-go size-5" />
                        </button>
                        <button type="button" class="pos-di-get" data-kind="sample" wire:click="downloadSample">
                            <span class="pos-di-get-icon" aria-hidden="true"><x-filament::icon icon="heroicon-o-table-cells" class="size-5" /></span>
                            <span class="pos-di-get-body"><span class="pos-di-get-label">Download sample workbook</span></span>
                            <x-filament::icon icon="heroicon-m-arrow-down-tray" class="pos-di-get-go size-5" />
                        </button>
                        <ul class="pos-di-tips">
                            <li><x-filament::icon icon="heroicon-m-check-circle" />Use names or codes</li>
                            <li><x-filament::icon icon="heroicon-m-check-circle" />Dates: YYYY-MM-DD or DD-MM-YYYY</li>
                        </ul>
                    </aside>
                </div>

                <section class="pos-di-card" aria-labelledby="mu-order-title">
                    <div class="pos-di-card-head">
                        <span class="pos-di-step" aria-hidden="true"><x-filament::icon icon="heroicon-m-arrows-up-down" class="size-4" /></span>
                        <div>
                            <h3 class="pos-di-card-title" id="mu-order-title">Worksheets, in run order</h3>
                            @if (count($wb['sheets']) < $wb['all'])<p class="pos-di-card-sub">{{ count($wb['sheets']) }} of {{ $wb['all'] }} worksheets: the ones you may upload</p>@endif
                        </div>
                    </div>
                    <div class="pos-step-table-wrap" tabindex="0" role="region" aria-label="Worksheets in run order">
                        <table class="pos-step-table">
                            <thead><tr><th scope="col" class="is-num">Step</th><th scope="col">Worksheet</th><th scope="col">What it holds</th><th scope="col">Runs after</th></tr></thead>
                            <tbody>
                                @foreach ($wb['sheets'] as $sheet)
                                    <tr>
                                        <td class="is-num">{{ $sheet['stage'] }}</td>
                                        <td class="is-strong">{{ $sheet['title'] }}</td>
                                        <td class="is-quiet">{{ $sheet['about'] }}</td>
                                        <td class="is-quiet">{{ implode(', ', $sheet['after']) ?: '—' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </section>

                @include('filament.imports.master-upload-history', ['uploads' => $this->previous()])
            @else
                {{-- Steps 3 and 4: check, approve, import --}}
                @php($r = $this->review())
                @php($import = $r['import'])
                <div class="pos-mu" @if ($r['active']) wire:poll.3s="refreshStatus" @endif>
                    @include('filament.imports.master-upload-flow', ['at' => $this->step()])
                    @if ($r['checking'])
                        @include('filament.imports.workbook-check-live', ['live' => $r['live'], 'import' => $import])
                    @elseif ($import->status === 'failed' && $import->imported_at === null)
                        <x-pos.step-banner tone="blocked" title="The workbook could not be checked" :sub="$import->error">
                            <x-slot name="aside"><x-filament::button icon="heroicon-m-arrow-path" wire:click="uploadAgain">Upload a corrected workbook</x-filament::button></x-slot>
                        </x-pos.step-banner>
                    @elseif ($r['names']['first'])
                        {{-- Step 3: names first. Every name the workbook uses that HumIQ does not know, once each; then the rows are checked again once. --}}
                        @livewire(\App\Livewire\Resolution\ReferenceReview::class, ['report' => $r['references'], 'scope' => 'employee_imports:'.$import->id, 'namesFirst' => true], key('names-'.$import->id.'-'.$this->referencesRevision))
                        <p class="pos-flow-else">
                            <button type="button" class="pos-link" wire:click="downloadErrors">Download the errors</button>
                            <button type="button" class="pos-link" wire:click="uploadAgain">Upload a corrected file</button>
                        </p>
                    @else
                        @php($running = in_array($import->status, ['importing', 'imported', 'failed'], true))
                        @php($errorRows = (int) $import->error_count)
                        @if ($import->status === 'validated')
                            @if ($r['blocked'] !== [])
                                <x-pos.step-banner tone="blocked" title="{{ count($r['blocked']) }} worksheet(s) cannot be imported" sub="Fix: {{ implode(', ', $r['blocked']) }}" />
                            @elseif ($r['review_rows'] > 0)
                                <x-pos.step-banner tone="warning" title="{{ $r['review_rows'] }} row(s) may be people already on file" sub="Open each worksheet to decide." />
                            @elseif ($r['names']['decide'] > 0)
                                <x-pos.step-banner tone="warning" title="{{ $r['names']['decide'] }} {{ $r['names']['decide'] === 1 ? 'name is' : 'names are' }} not matched" sub="Their rows stay out until matched.">
                                    <x-slot name="aside"><x-filament::button icon="heroicon-m-check" wire:click="matchNames">Match {{ $r['names']['decide'] === 1 ? 'it' : 'them' }} now</x-filament::button></x-slot>
                                </x-pos.step-banner>
                            @elseif ($errorRows > 0)
                                <x-pos.step-banner tone="warning" title="{{ $errorRows }} row(s) have errors and will not be imported" />
                            @elseif ((int) $import->create_count + (int) $import->update_count + $r['waiting'] === 0)
                                <x-pos.step-banner tone="warning" title="Nothing to import" sub="Every row is already on file." />
                            @else
                                <x-pos.step-banner tone="clear" title="Every row checked out" />
                            @endif
                        @elseif ($import->status === 'approved' && $r['can_start'])
                            <x-pos.step-banner tone="pending" title="Approved{{ $import->approver ? ' by '.$import->approver->name : '' }}">
                                <x-slot name="aside"><x-filament::button color="success" icon="heroicon-m-play" wire:click="startImport">Start import</x-filament::button></x-slot>
                            </x-pos.step-banner>
                        @elseif ($import->status === 'approved')
                            <x-pos.step-banner tone="pending" title="Approved{{ $import->approver ? ' by '.$import->approver->name : '' }}" sub="The uploader or approver starts it." />
                        @elseif ($import->status === 'importing')
                            <x-pos.step-banner tone="pending" title="Importing{{ $r['progress']['sheet'] ? ': '.$r['progress']['sheet'] : '' }}" sub="{{ \App\Support\Money\IndianNumber::format($r['progress']['done']) }} of {{ \App\Support\Money\IndianNumber::format($r['progress']['total']) }} rows done">
                                <span class="pos-step-meter" style="--pct: {{ $r['progress']['percent'] }}; --tone: var(--pos-primary)" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $r['progress']['percent'] }}" aria-label="Import progress"><span></span></span>
                            </x-pos.step-banner>
                        @else
                            @php($notDone = ($r['outcomes']['partial'] ?? 0) + ($r['outcomes']['failed'] ?? 0))
                            <x-pos.step-banner :tone="$import->status === 'failed' ? 'blocked' : ($notDone > 0 || (int) $import->failure_count > 0 ? 'warning' : 'clear')"
                                :title="$import->status === 'failed' ? 'The import did not finish' : ($notDone > 0 ? 'Imported, with '.$notDone.' worksheet(s) partly done or failed' : ((int) $import->failure_count > 0 ? 'Imported, with '.$import->failure_count.' row(s) that failed' : 'Import finished'))"
                                :sub="$import->error ?? ($notDone > 0 ? 'The error workbook lists what to fix.' : null)" />
                        @endif

                        <dl class="pos-step-stats">
                            @if ($running)
                                <div class="pos-step-stat" data-tone="clear"><dt>Added</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->create_count) }}</dd></div>
                                <div class="pos-step-stat" data-tone="idle"><dt>Updated</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->update_count) }}</dd></div>
                                <div class="pos-step-stat"><dt>Skipped</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->skip_count) }}</dd></div>
                                <div class="pos-step-stat" data-tone="{{ (int) $import->failure_count > 0 ? 'blocked' : 'clear' }}"><dt>Failed when run</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->failure_count) }}</dd></div>
                                <div class="pos-step-stat" data-tone="{{ (int) $import->error_count > 0 ? 'warning' : 'clear' }}"><dt>Left out (errors)</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->error_count) }}</dd></div>
                            @else
                                <div class="pos-step-stat"><dt>Rows</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->row_count) }}</dd></div>
                                <div class="pos-step-stat" data-tone="clear"><dt>To add</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->create_count) }}</dd></div>
                                <div class="pos-step-stat" data-tone="idle"><dt>To update</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->update_count) }}</dd></div>
                                @if ($r['waiting'] > 0)<div class="pos-step-stat" data-tone="pending"><dt>Wait for earlier worksheets</dt><dd>{{ \App\Support\Money\IndianNumber::format($r['waiting']) }}</dd></div>@endif
                                <div class="pos-step-stat"><dt>Unchanged or skipped</dt><dd>{{ \App\Support\Money\IndianNumber::format((int) $import->skip_count) }}</dd></div>
                                <div class="pos-step-stat" data-tone="{{ $errorRows > 0 ? 'blocked' : 'clear' }}"><dt>With errors</dt><dd>{{ \App\Support\Money\IndianNumber::format($errorRows) }}</dd></div>
                            @endif
                        </dl>

                        @foreach ($r['warnings'] as $warning)
                            <div class="pos-di-note" data-tone="warning"><x-filament::icon icon="heroicon-m-information-circle" /><span>{{ $warning }}</span></div>
                        @endforeach
                        @if ($r['waiting_for'])
                            <div class="pos-di-note"><x-filament::icon icon="heroicon-m-user-group" /><span>{{ $r['waiting_for'] }}</span></div>
                        @endif

                        @if (! $running && ! empty($r['references']['entries'] ?? []))
                            @php($n = $r['names'])
                            <section class="pos-flow-names" aria-label="Names in the workbook" @if ($this->namesOpen) data-open @endif>
                                <div class="pos-flow-names-line">
                                    <x-filament::icon icon="heroicon-o-arrows-right-left" />
                                    <p><strong>Names</strong> {{ collect([
                                        $n['matched'] ? \App\Support\Money\IndianNumber::format($n['matched']).' matched by HumIQ' : null,
                                        $n['settled'] ? $n['settled'].' answered by you' : null,
                                        $n['decide'] ? $n['decide'].' not answered' : null,
                                        $n['fix'] ? $n['fix'].' to correct in the file' : null,
                                    ])->filter()->implode(' · ') ?: 'Every name is matched.' }}</p>
                                    {{-- Unanswered names are matched on their own step ("Match them now" above). --}}
                                    @if ($n['decide'] === 0)<button type="button" class="pos-btn pos-btn-ghost pos-btn-sm" wire:click="toggleNames" aria-expanded="{{ $this->namesOpen ? 'true' : 'false' }}">{{ $this->namesOpen ? 'Hide' : 'See the names' }}</button>@endif
                                </div>
                                @if ($this->namesOpen && $n['decide'] === 0)
                                    @livewire(\App\Livewire\Resolution\ReferenceReview::class, ['report' => $r['references'], 'scope' => 'employee_imports:'.$import->id], key('refs-'.$import->id.'-'.$this->referencesRevision))
                                @endif
                            </section>
                        @endif

                        @if (! $running && $r['error_kinds'] !== [])
                            <section class="pos-di-card" aria-labelledby="mu-kinds-title">
                                <div class="pos-di-card-head">
                                    <span class="pos-di-step" aria-hidden="true"><x-filament::icon icon="heroicon-m-list-bullet" class="size-4" /></span>
                                    <div>
                                        <h3 class="pos-di-card-title" id="mu-kinds-title">What to fix</h3>
                                    </div>
                                </div>
                                <div class="pos-step-table-wrap" tabindex="0" role="region" aria-label="Problems, most common first">
                                    <table class="pos-step-table pos-mu-kinds">
                                        <thead><tr><th scope="col">Problem</th><th scope="col" class="is-num">Rows</th><th scope="col">Where (first rows)</th></tr></thead>
                                        <tbody>
                                            @foreach ($r['error_kinds'] as $kind)
                                                <tr>
                                                    <td>{{ $kind['problem'] }}</td>
                                                    <td class="is-num pos-mu-bad">{{ \App\Support\Money\IndianNumber::format((int) $kind['rows']) }}</td>
                                                    <td class="is-quiet">
                                                        @foreach ((array) $kind['sheets'] as $sheetTitle => $sheetRows)
                                                            <span class="pos-mu-kind-rows">{{ $sheetTitle }}: {{ $sheetRows === [] ? '' : 'row'.(count($sheetRows) === 1 ? ' ' : 's ').implode(', ', $sheetRows) }}{{ count($sheetRows) >= 8 ? ' …' : '' }}</span>
                                                        @endforeach
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                                <div class="pos-di-actions">
                                    <x-filament::button color="gray" icon="heroicon-m-document-arrow-down" wire:click="downloadErrors">Download error workbook</x-filament::button>
                                    @if (count($r['error_kinds']) >= \App\Domain\Employment\Imports\Workbooks\WorkbookImports::ERROR_KINDS)
                                        <span class="pos-di-card-sub">Top {{ count($r['error_kinds']) }} only</span>
                                    @endif
                                </div>
                            </section>
                        @endif

                        <section class="pos-di-card" aria-labelledby="mu-sheets-title">
                            <div class="pos-di-card-head">
                                <span class="pos-di-step" aria-hidden="true">{{ $running ? 4 : 3 }}</span>
                                <div>
                                    <h3 class="pos-di-card-title" id="mu-sheets-title">Worksheets</h3>
                                    <p class="pos-di-card-sub">{{ $import->original_name }} · uploaded by {{ $import->uploader?->name ?? '—' }} · {{ \App\Domain\Employment\Imports\Workbooks\WorkbookImports::MODES[$import->options['mode'] ?? 'both'][0] ?? '' }}</p>
                                </div>
                            </div>
                            @if ($running && $import->status !== 'importing')
                                <ul class="pos-mu-outcomes" aria-label="How the worksheets ended">
                                    @foreach (\App\Domain\Employment\Imports\Workbooks\WorkbookImports::OUTCOMES as $key => $label)
                                        @if (($r['outcomes'][$key] ?? 0) > 0)
                                            <li data-outcome="{{ $key }}"><strong>{{ $r['outcomes'][$key] }}</strong> {{ mb_strtolower($label) }}</li>
                                        @endif
                                    @endforeach
                                </ul>
                            @endif
                            <div class="pos-step-table-wrap" tabindex="0" role="region" aria-label="Worksheets">
                                <table class="pos-step-table">
                                    <thead>
                                        <tr>
                                            <th scope="col" class="is-num">Step</th><th scope="col">Worksheet</th><th scope="col" class="is-num">Rows</th>
                                            @if ($running)
                                                <th scope="col" class="is-num">Added</th><th scope="col" class="is-num">Updated</th><th scope="col" class="is-num">Skipped</th><th scope="col" class="is-num">Failed</th><th scope="col">Outcome</th>
                                            @else
                                                <th scope="col" class="is-num">Checked in full</th><th scope="col" class="is-num">Waiting</th><th scope="col" class="is-num">Blocked</th><th scope="col" class="is-num">Errors</th><th scope="col">What it will do</th>
                                            @endif
                                            <th scope="col"><span class="sr-only">Rows</span></th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($r['sheets'] as $sheet)
                                            <tr wire:key="mu-sheet-{{ md5($sheet['title']) }}">
                                                <td class="is-num">{{ $sheet['stage'] }}</td>
                                                <td class="is-strong">{{ $sheet['title'] }}
                                                    @if ($sheet['after'] !== [])<span class="pos-mu-after">after {{ implode(', ', $sheet['after']) }}</span>@endif
                                                    @foreach ($sheet['waits_for'] as $provider => $n)
                                                        <span class="pos-mu-after">{{ $n['waiting'] > 0 ? 'waits for '.$provider.' ('.$n['waiting'].')' : '' }}{{ $n['waiting'] > 0 && $n['blocked'] > 0 ? ' · ' : '' }}{{ $n['blocked'] > 0 ? 'blocked by '.$provider.' ('.$n['blocked'].')' : '' }}</span>
                                                    @endforeach
                                                </td>
                                                <td class="is-num">{{ \App\Support\Money\IndianNumber::format((int) $sheet['rows']) }}</td>
                                                @if ($running)
                                                    <td class="is-num">{{ $sheet['create'] }}</td><td class="is-num">{{ $sheet['update'] }}</td><td class="is-num">{{ $sheet['skip'] }}</td>
                                                    <td class="is-num {{ $sheet['failed'] > 0 ? 'pos-mu-bad' : '' }}">{{ $sheet['failed'] }}</td>
                                                    <td class="is-quiet">
                                                        @if ($import->status === 'importing' && ($import->options['progress']['sheet'] ?? null) === $sheet['title'])Running · {{ $sheet['done'] }} of {{ $sheet['rows'] }}
                                                        @elseif ($import->status === 'importing' && $sheet['outcome'] === 'not_run')Waiting its turn
                                                        @else<span class="pos-mu-outcome" data-outcome="{{ $sheet['outcome'] }}">{{ \App\Domain\Employment\Imports\Workbooks\WorkbookImports::OUTCOMES[$sheet['outcome']] }}</span>{{ $sheet['problem'] ?? $sheet['error'] ? ' · '.($sheet['problem'] ?? $sheet['error']) : '' }}
                                                        @endif
                                                    </td>
                                                @else
                                                    <td class="is-num">{{ $sheet['checked'] }}</td><td class="is-num">{{ $sheet['waiting'] ?: '—' }}</td>
                                                    <td class="is-num {{ $sheet['blocked'] > 0 ? 'pos-mu-bad' : '' }}">{{ $sheet['blocked'] ?: '—' }}</td>
                                                    <td class="is-num {{ $sheet['other_errors'] > 0 ? 'pos-mu-bad' : '' }}">{{ $sheet['other_errors'] }}</td>
                                                    <td class="is-quiet">{{ $sheet['problem'] ?? ($sheet['review'] > 0 ? $sheet['review'].' row(s) to decide' : 'Adds '.$sheet['create'].' · updates '.$sheet['update'].' · skips '.$sheet['skip'].(($sheet['warnings'] ?? []) !== [] ? ' · '.implode(' ', $sheet['warnings']) : '')) }}</td>
                                                @endif
                                                <td class="is-end">
                                                    @if ($sheet['waiting'] + $sheet['errors'] + $sheet['failed'] > 0)<button type="button" class="pos-link" wire:click="showRows(@js($sheet['title']))">{{ $this->rowsSheet === $sheet['title'] ? 'Hide rows' : 'Rows' }}</button>@endif
                                                    @if ($sheet['url'])<a class="pos-link" href="{{ $sheet['url'] }}">Open</a>@endif
                                                </td>
                                            </tr>
                                            @if ($this->rowsSheet === $sheet['title'])
                                                <tr wire:key="mu-rows-{{ md5($sheet['title']) }}">
                                                    <td colspan="9">
                                                        <table class="pos-step-table pos-mu-rows">
                                                            <caption class="sr-only">Rows to look at in {{ $sheet['title'] }}</caption>
                                                            <thead><tr><th scope="col" class="is-num">Row</th><th scope="col">Status</th><th scope="col">What to know</th><th scope="col">Depends on</th></tr></thead>
                                                            <tbody>
                                                                @foreach ($this->sheetRows() as $row)
                                                                    <tr><td class="is-num">{{ $row['row'] }}</td><td>{{ $row['status'] }}</td><td>{{ $row['problem'] }}</td><td class="is-quiet">{{ $row['depends'] ?: '—' }}</td></tr>
                                                                @endforeach
                                                            </tbody>
                                                        </table>
                                                        <p class="pos-di-card-sub">First 50 rows</p>
                                                    </td>
                                                </tr>
                                            @endif
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>

                            @if ($r['can_approve'])
                                {{ $this->form }}
                            @endif

                            <div class="pos-di-actions">
                                @if (! $running && $import->status !== 'approved')
                                    <x-filament::button color="gray" icon="heroicon-m-arrow-path" wire:click="uploadAgain">Upload a corrected workbook</x-filament::button>
                                @endif
                                <x-filament::button color="gray" icon="heroicon-m-document-arrow-down" wire:click="downloadErrors">Download error workbook</x-filament::button>
                                @if ($running && $import->status !== 'importing')
                                    <a class="pos-btn pos-btn-ghost" href="{{ \App\Filament\Pages\MasterImport::getUrl(['workbook' => $this->workbook]) }}" wire:navigate>Upload another workbook</a>
                                @endif
                                @if ($r['can_send'])
                                    <div class="pos-di-actions-end">
                                        <x-filament::button size="lg" icon="heroicon-m-paper-airplane" wire:click="sendForApproval" wire:target="sendForApproval">Send for approval</x-filament::button>
                                    </div>
                                @elseif ($r['can_approve'])
                                    @php($rowsToGo = (int) $import->create_count + (int) $import->update_count + $r['waiting'])
                                    <div class="pos-di-actions-end">
                                        <x-filament::button size="lg" color="success" icon="heroicon-m-play" wire:click="approve" wire:target="approve"
                                            wire:confirm="Import {{ $rowsToGo }} row(s)? Rows with errors stay out.">
                                            Approve and import {{ \App\Support\Money\IndianNumber::format($rowsToGo) }} row(s)
                                        </x-filament::button>
                                    </div>
                                @endif
                            </div>
                        </section>
                    @endif
                </div>
            @endif
        </div>
    @endif
</x-filament-panels::page>
