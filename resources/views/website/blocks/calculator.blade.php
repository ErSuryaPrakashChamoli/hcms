{{--
    Calculator (gratuity, CTC → in-hand, leave encashment, notice period, income tax, PF, statutory bonus): fields and
    results here, the working in resources/js/site.js. Estimates only; the note explains the assumptions. Nothing typed
    here is sent anywhere.
--}}
@php
    $kind = array_key_exists($d['kind'] ?? '', \App\Domain\Website\Support\SiteDefaults::CALCULATORS) ? $d['kind'] : 'gratuity';
    $uid = 'calc-'.$index;
    // A wide field takes the whole row; the rest sit in pairs whose labels, boxes and hints line up (site.css .is-pair).
    $num = fn (string $name, string $label, string $value, string $hint = '', string $step = '1', bool $wide = false) => compact('name', 'label', 'value', 'hint', 'step', 'wide');
    $fields = match ($kind) {
        'gratuity' => [$num('salary', 'Last drawn monthly wages (₹)', '50000', 'Basic + DA, plus allowances above half of pay', wide: true), $num('years', 'Years of service', '7'), $num('months', 'Additional months', '8', 'Months beyond full years')],
        'ctc' => [$num('ctc', 'Annual CTC (₹)', '1200000', wide: true), $num('basic_pct', 'Basic as % of CTC', '40', '', '0.5'), $num('hra_pct', 'HRA as % of basic', '50', '50% metro, 40% elsewhere', '0.5')],
        'leave_encashment' => [$num('salary', 'Monthly salary (₹)', '40000', 'The pay encashment is worked on, often basic + DA'), $num('days', 'Leave days to encash', '15', '', '0.5')],
        'notice' => [$num('notice_days', 'Notice period (days)', '60'), $num('waived', 'Days waived by the employer', '0'), $num('salary', 'Monthly basic for recovery (₹)', '40000', wide: true)],
        'income_tax' => [$num('salary', 'Annual salary (₹)', '1500000', 'Gross salary for the year, before any deduction', wide: true), $num('basic', 'Basic + DA a year (₹)', '600000', 'For the HRA exemption and the employer NPS limit'),
            $num('other', 'Other income a year (₹)', '0', 'Interest, rent and the like'), $num('nps_employer', 'Employer’s NPS contribution a year (₹)', '0', 'Both regimes allow it, within a share of basic + DA')],
        'pf' => [$num('wages', 'Monthly PF wages (₹)', '30000', 'Basic + DA, plus the allowances above half of pay', wide: true), $num('age', 'Your age', '30'), $num('retire_age', 'Retirement age', '58'),
            $num('balance', 'PF balance today (₹)', '0'), $num('increase', 'Yearly pay rise (%)', '5', '', '0.5'),
            $num('interest', 'EPF interest rate (% a year)', (string) ($d['interest_rate'] ?? \App\Domain\Website\Support\CalculatorRules::PF_INTEREST_RATE), 'Declared each year by the EPFO: 8.25% for 2025-26', '0.01'), $num('vpf', 'Voluntary PF (% of wages)', '0', 'Optional, on top of the 12%', '0.5')],
        'bonus' => [$num('wages', 'Monthly wages (₹)', '15000', 'Basic + DA, plus the allowances above half of pay', wide: true), $num('months', 'Months worked in the year', '12'), $num('rate', 'Bonus rate (%)', '8.33', 'From the minimum to the maximum below', '0.01')],
        default => [],
    };
    $rules = \App\Domain\Website\Support\CalculatorRules::class;
    // Owner, 2026-11-28: professional tax and LWF only once the state is chosen, from that state's rules.
    $states = $kind === 'ctc' ? $rules::states() : [];
    // Owner, 2026-11-29: the figures are the rule versions in force today.
    $figures = $kind === 'ctc' ? $rules::ctc() : [];
    // Owner, 2026-11-29: income tax, PF and bonus read the rule version in force, or the figures set on the page in the CMS.
    $ruled = array_key_exists($kind, $rules::RULES) ? $rules::forBlock($kind, $d) : null;
    $p = $ruled['params'] ?? [];
    $wages = $kind === 'bonus' ? \App\Domain\Website\Support\MinimumWages::forBlock($d) : [];
    $note = \App\Domain\Website\Support\SiteCatalogue::calculatorNote($kind, $d['note'] ?? null, $ruled);
    $money = fn ($amount) => $rules::inr((int) round((float) $amount));
@endphp
<section class="ps-section ps-tool" data-ps-calc="{{ $kind }}" data-ceiling="{{ (int) ($d['ceiling'] ?? 0) }}" @if ($kind === 'ctc') data-rules="{{ json_encode($figures) }}" data-states="{{ json_encode($states) }}" @endif
    @if ($ruled) data-rules="{{ json_encode($p) }}" data-figures="{{ $ruled['source'] }}" @endif
    @if ($kind === 'income_tax') data-tax-year="{{ $ruled['tax_year'] ?? '' }}" @endif
    @if ($kind === 'bonus') data-wages="{{ json_encode($wages) }}" @endif>
    <div class="ps-wrap">
        <div class="ps-section-head">
            @if (filled($d['eyebrow'] ?? null))<p class="ps-eyebrow">{{ $d['eyebrow'] }}</p>@endif
            <h1 class="ps-h2">{{ $d['heading'] ?? 'Calculator' }}</h1>
            @if (filled($d['text'] ?? null))<p class="ps-lead">{{ $d['text'] }}</p>@endif
        </div>
        <div class="ps-tool-grid">
            <form class="ps-form ps-tool-form" onsubmit="return false" aria-label="Calculator inputs">
                @if ($kind === 'gratuity')
                    <div class="ps-field is-wide">
                        <label for="{{ $uid }}-covered">Is the organisation covered by the Payment of Gratuity Act?</label>
                        <select id="{{ $uid }}-covered" data-field="covered"><option value="1">Yes (10 or more employees)</option><option value="0">No</option></select>
                    </div>
                    <div class="ps-field is-wide">
                        <label for="{{ $uid }}-term">Employment</label>
                        <select id="{{ $uid }}-term" data-field="term"><option value="permanent">Permanent (gratuity after five years)</option><option value="fixed">Fixed-term contract (gratuity after one year, pro rata)</option></select>
                    </div>
                @endif
                @if ($kind === 'notice')
                    <div class="ps-field is-wide">
                        <label for="{{ $uid }}-resigned">Resignation date</label>
                        <input id="{{ $uid }}-resigned" type="date" data-field="resigned" value="{{ now()->toDateString() }}">
                    </div>
                    <div class="ps-field is-wide">
                        <label for="{{ $uid }}-leaving">Actual last day (optional)</label>
                        <input id="{{ $uid }}-leaving" type="date" data-field="leaving">
                    </div>
                @endif
                @foreach ($fields as $f)
                    <div class="ps-field {{ $f['wide'] ? 'is-wide' : 'is-pair' }}">
                        <label for="{{ $uid }}-{{ $f['name'] }}">{{ $f['label'] }}</label>
                        <div class="ps-field-box">
                            <input id="{{ $uid }}-{{ $f['name'] }}" type="number" inputmode="decimal" min="0" step="{{ $f['step'] }}" value="{{ $f['value'] }}" data-field="{{ $f['name'] }}">
                            @if ($f['hint'])<span class="ps-field-hint">{{ $f['hint'] }}</span>@endif
                        </div>
                    </div>
                @endforeach
                @if ($kind === 'ctc')
                    <div class="ps-field is-wide">
                        <label for="{{ $uid }}-state">State the employee works in</label>
                        {{-- Owner, 2026-11-29: a plain click must open a list one can read. The native list was taller than
                             the room below the field, so the browser drew it over the field and the click's release picked
                             whichever state lay under the pointer. site.js turns this select into a searchable picker that
                             opens beside the field (the select stays the value the calculator reads, and the fallback). --}}
                        <select id="{{ $uid }}-state" data-field="state" data-ps-picker data-search="Type to find a state" data-clear="No state: leave out professional tax and LWF" data-legend="PT = professional tax · LWF = labour welfare fund">
                            <option value="">Choose a state to include professional tax and LWF</option>
                            @foreach (collect($states)->sortBy('name') as $code => $state)
                                <option value="{{ $code }}" data-name="{{ $state['name'] }}" data-tags="{{ implode(',', array_keys(array_filter(['PT' => $state['pt'] !== false, 'LWF' => $state['lwf'] !== false]))) }}">{{ $state['name'] }} — {{ match (true) { $state['pt'] !== false && $state['lwf'] !== false => 'PT and LWF', $state['pt'] !== false => 'PT, no LWF', $state['lwf'] !== false => 'LWF, no PT', default => 'no PT, no LWF' } }}</option>
                            @endforeach
                        </select>
                        <span class="ps-field-hint">Professional tax and the labour welfare fund are state levies: nothing is deducted for them until the state is known.</span>
                    </div>
                    <div class="ps-field is-wide ps-checkline" role="group" aria-labelledby="{{ $uid }}-pf">
                        <span class="ps-checkline-title" id="{{ $uid }}-pf">Provident fund</span>
                        <label><input type="checkbox" data-field="pf_cap" checked> Restrict PF to the {{ $rules::inr((int) $figures['pf_ceiling']) }} wage ceiling</label>
                        <label><input type="checkbox" data-field="pf_opt_out" aria-describedby="{{ $uid }}-pf-opt-out"> Employee has opted out of PF</label>
                        <span class="ps-field-hint" id="{{ $uid }}-pf-opt-out" data-ps-hint="pf_opt_out">Only when PF wages (basic + DA) are above {{ $rules::inr((int) $figures['pf_ceiling']) }} at joining and the employee has never been a PF member.</span>
                    </div>
                    <div class="ps-field is-wide ps-checkline" role="group" aria-labelledby="{{ $uid }}-esi">
                        <span class="ps-checkline-title" id="{{ $uid }}-esi">ESI</span>
                        <label><input type="checkbox" data-field="esi_on" checked> The establishment is covered by ESI</label>
                        <label><input type="checkbox" data-field="esi_disability"> Employee has a disability (ESI limit {{ $rules::inr((int) $figures['esi_ceiling_disability']) }})</label>
                    </div>
                    <div class="ps-field is-wide ps-checkline" role="group" aria-labelledby="{{ $uid }}-gratuity">
                        <span class="ps-checkline-title" id="{{ $uid }}-gratuity">Gratuity</span>
                        <label><input type="checkbox" data-field="gratuity_in_ctc"> Gratuity is part of CTC ({{ $rules::percent((float) $figures['gratuity']) }} of wages under the Labour Codes)</label>
                    </div>
                @endif
                @if ($kind === 'income_tax')
                    <div class="ps-field is-pair">
                        <label for="{{ $uid }}-age">Age</label>
                        <div class="ps-field-box">
                            <select id="{{ $uid }}-age" data-field="age"><option value="below60">Below 60</option><option value="senior">60 to 79</option><option value="super_senior">80 or more</option></select>
                            <span class="ps-field-hint">The old regime's slabs depend on it</span>
                        </div>
                    </div>
                    <div class="ps-field is-wide ps-checkline" role="group" aria-labelledby="{{ $uid }}-employer">
                        <span class="ps-checkline-title" id="{{ $uid }}-employer">Employer</span>
                        <label><input type="checkbox" data-field="government"> The employer is the Central or a State Government (employer NPS counts up to {{ $rules::percent((float) ($p['government_nps_rate'] ?? 0.14)) }} in both regimes)</label>
                    </div>
                    @php
                        $old = $p['old'] ?? [];
                        $limit = fn (string $section) => is_numeric($old['limits'][$section] ?? null) ? 'Up to '.$money($old['limits'][$section]) : 'No limit';
                        $d80 = (array) ($old['limits']['80D'] ?? []);
                        $oldOnly = [
                            ['hra', 'HRA received a year (₹)', 'Only with rent paid'], ['rent', 'Rent paid a year (₹)', ''],
                            ['pt', 'Professional tax paid a year (₹)', 'Deducted from salary in the old regime'],
                            ['c80', 'Section 80C (₹)', $limit('80C').': your PF, PPF, ELSS, life insurance, home-loan principal'],
                            ['nps1b', 'Own NPS, 80CCD(1B) (₹)', $limit('80CCD1B')],
                            ['health', 'Health insurance: self, spouse, children (₹)', isset($d80['self_family']) ? 'Up to '.$money($d80['self_family']).(isset($d80['self_family_senior']) ? ', '.$money($d80['self_family_senior']).' at 60 or more' : '') : ''],
                            ['health_parents', 'Health insurance: parents (₹)', isset($d80['parents']) ? 'Up to '.$money($d80['parents']).(isset($d80['parents_senior']) ? ', '.$money($d80['parents_senior']).' if they are senior citizens' : '') : ''],
                            ['home_loan', 'Home-loan interest, self-occupied house (₹)', isset($old['house_property_interest_limit']) ? 'Up to '.$money($old['house_property_interest_limit']) : 'Not counted'],
                            ['other_deductions', 'Other deductions (₹)', 'Education-loan interest (80E), donations (80G), savings interest (80TTA, up to '.$money($old['limits']['80TTA'] ?? 10000).')'],
                        ];
                    @endphp
                    <div class="ps-field is-wide ps-subform" role="group" aria-labelledby="{{ $uid }}-old">
                        <span class="ps-checkline-title" id="{{ $uid }}-old">Only the old regime allows these</span>
                        <div class="ps-subform-grid">
                            @foreach ($oldOnly as [$name, $label, $hint])
                                <div class="ps-field is-pair">
                                    <label for="{{ $uid }}-{{ $name }}">{{ \App\Domain\Compliance\Support\TaxSections::translate($label) }}</label>
                                    <div class="ps-field-box">
                                        <input id="{{ $uid }}-{{ $name }}" type="number" inputmode="decimal" min="0" step="1" value="{{ ['c80' => '150000', 'pt' => '2500'][$name] ?? '0' }}" data-field="{{ $name }}">
                                        @if ($hint)<span class="ps-field-hint">{{ \App\Domain\Compliance\Support\TaxSections::translate($hint) }}</span>@endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                        {{-- Income-tax Rules, 2026 r.279: 50% of basic + DA in these eight cities from tax year 2026-27, 40% elsewhere. --}}
                        <label class="ps-checkline-option"><input type="checkbox" data-field="metro"> The rented home is in Delhi, Mumbai, Kolkata, Chennai, Bengaluru, Hyderabad, Pune or Ahmedabad (50% of basic + DA; 40% elsewhere)</label>
                        <label class="ps-checkline-option"><input type="checkbox" data-field="parents_senior"> Parents are senior citizens</label>
                    </div>
                @endif
                @if ($kind === 'pf')
                    <div class="ps-field is-wide ps-checkline" role="group" aria-labelledby="{{ $uid }}-pfcap">
                        <span class="ps-checkline-title" id="{{ $uid }}-pfcap">Provident fund</span>
                        <label><input type="checkbox" data-field="pf_cap" checked> The employer restricts PF to the {{ $money($p['wage_ceiling'] ?? 25000) }} wage ceiling</label>
                        <label><input type="checkbox" data-field="eps_member" checked aria-describedby="{{ $uid }}-eps"> A member of the pension scheme (EPS)</label>
                        <span class="ps-field-hint" id="{{ $uid }}-eps">Not if PF wages were above {{ $money($p['wage_ceiling'] ?? 25000) }} when you first joined: then the whole employer share goes to the PF account.</span>
                    </div>
                @endif
                @if ($kind === 'bonus')
                    <div class="ps-field is-wide ps-checkline" role="group" aria-labelledby="{{ $uid }}-days">
                        <span class="ps-checkline-title" id="{{ $uid }}-days">Days worked</span>
                        <label><input type="checkbox" data-field="worked" checked> Worked at least {{ (int) ($p['minimum_days'] ?? 30) }} days in the accounting year</label>
                    </div>
                    <div class="ps-field is-wide">
                        <label for="{{ $uid }}-mw-state">Minimum wage of</label>
                        <select id="{{ $uid }}-mw-state" data-field="mw_state" data-ps-picker data-search="Type to find a state" data-clear="No state: type the minimum wage">
                            <option value="">Choose the state (or the Central sphere)</option>
                            @foreach ($wages as $code => $row)
                                <option value="{{ $code }}" data-name="{{ $row['name'] }}">{{ $row['name'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="ps-field is-pair">
                        <label for="{{ $uid }}-mw-skill">Skill</label>
                        <div class="ps-field-box">
                            <select id="{{ $uid }}-mw-skill" data-field="mw_skill">
                                @foreach (\App\Domain\Website\Support\MinimumWages::SKILLS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
                            </select>
                        </div>
                    </div>
                    <div class="ps-field is-pair">
                        <label for="{{ $uid }}-minimum-wage">Minimum wage a month (₹)</label>
                        <div class="ps-field-box">
                            <input id="{{ $uid }}-minimum-wage" type="number" inputmode="decimal" min="0" step="1" data-field="minimum_wage">
                            <span class="ps-field-hint" data-ps-hint="minimum_wage">Bonus is worked out on {{ $money($p['calculation_ceiling'] ?? 7000) }} a month or the minimum wage, if higher.</span>
                        </div>
                    </div>
                @endif
                @if ($kind === 'leave_encashment')
                    <div class="ps-field is-wide">
                        <label for="{{ $uid }}-divisor">Days in a month for the per-day rate</label>
                        <select id="{{ $uid }}-divisor" data-field="divisor"><option value="30">30 days</option><option value="26">26 working days</option></select>
                    </div>
                @endif
            </form>
            {{-- Owner, 2026-11-29: the panel stays pinned under the header while the form is filled in. It is never taller
                 than the window (the long CTC breakdown scrolls inside it, the figure on top stays put), and the
                 assumptions sit below it on the page rather than in it. --}}
            <div class="ps-result" data-ps-result aria-live="polite">
                <p class="ps-result-label" data-ps-result-label>Estimate</p>
                <p class="ps-result-value" data-ps-result-value>—</p>
                <dl class="ps-result-rows" data-ps-result-rows aria-label="Breakdown"></dl>
            </div>
        </div>
        @if (filled($note))
            {{-- Outside the grid above: the pinned panel travels the whole grid, so a note inside it would end up beneath the panel. --}}
            <div class="ps-tool-grid ps-tool-foot">
                <div class="ps-tool-note">
                    <p class="ps-tool-note-title">How this estimate is worked out</p>
                    <p>{{ $note }}</p>
                </div>
            </div>
        @endif
    </div>
</section>
