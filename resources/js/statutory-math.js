/*
 * The public website's statutory arithmetic, kept apart from the page so it can be tested against the payroll engine
 * (tests/Feature/Website/CalculatorParityTest.php runs it through tests/js/statutory-math-runner.mjs). It mirrors, line
 * for line, App\Domain\Compliance\Services\StatutoryEngine (PF, ESI, professionalTax, labourWelfareFund),
 * App\Domain\Payroll\Support\CodeWages and App\Domain\Payroll\Services\StructureFormulas (what the company pays by law and,
 * inside CTC, the gratuity provision taken out of the balancing component). Every figure comes from the rule versions in force
 * (App\Domain\Website\Support\CalculatorRules::ctc() → data-rules); RULE_DEFAULTS is only the fallback before the rule
 * packs are loaded. The browser cannot call the PHP engine, so this copy exists by necessity; the parity test is what
 * keeps the two the same (2026-11-29 statutory audit).
 */

export const RULE_DEFAULTS = {
    pf_rate: 0.12, pf_employer_rate: 0.12, pf_ceiling: 25000, pf_admin_rate: 0.005, edli_rate: 0.005, edli_ceiling: 25000, pf_round: 'nearest',
    esi_employee: 0.0075, esi_employer: 0.0325, esi_ceiling: 21000, esi_ceiling_disability: 25000, esi_exempt_daily: 176, esi_daily_divisor: 26, esi_round: 'ceil',
    gratuity: 0.0481, code_share: 0.5,
};

/** The engine's rounding (StatutoryEngine::round): nearest rupee, up, down, or to the paisa. */
export const roundBy = (amount, mode) => {
    switch (mode) {
        case 'ceil': return Math.ceil(amount);
        case 'floor': return Math.floor(amount);
        case 'none': return Math.round(amount * 100) / 100;
        default: return Math.round(amount);
    }
};

/** The amount of the first band whose limit the value does not exceed (StatutoryEngine::slab). */
export const slab = (slabs, value) => {
    for (const [upper, amount] of slabs || []) if (upper === null || value <= Number(upper)) return Number(amount);
    return 0;
};

/** Whether the value falls in the open-ended top band (StatutoryEngine::inTopSlab). */
export const topBand = (slabs, value) => {
    for (const [upper] of slabs || []) if (upper === null || value <= Number(upper)) return upper === null;
    return false;
};

/** Professional tax for a month (StatutoryEngine::professionalTax, new tax regime, no gender exemption). */
export const ptFor = (p, pay, month) => {
    const factor = { monthly: 1, half_yearly: 6, annual: 12 }[p.basis || 'monthly'] || 1;
    const due = Array.isArray(p.deduction_months) ? p.deduction_months.map(Number) : null;
    if (due && !due.includes(month)) return 0;
    if (p.min_annual_salary != null) {
        const limit = typeof p.min_annual_salary === 'object' ? p.min_annual_salary.new : p.min_annual_salary;
        if (limit != null && pay * 12 <= Number(limit)) return 0;
    }
    const slabs = (p.month_slabs && (p.month_slabs[month] || p.month_slabs[String(month)])) || p.slabs || [];
    const income = pay * factor;
    let amount = slab(slabs, income);
    if (factor === 1) {
        const top = amount > 0 && topBand(slabs, income);
        if (month === 2 && p.february_amount != null && top) amount = Number(p.february_amount);
        if (month === 3 && p.march_amount != null && top) amount = Number(p.march_amount);
    } else if (!due) {
        amount = amount / factor;
    }
    return Math.round(amount * 100) / 100;
};

/** Labour welfare fund for a month, or null when nothing is due (StatutoryEngine::labourWelfareFund). */
export const lwfFor = (p, pay, month) => {
    if (!(p.months || []).map(Number).includes(month) || pay <= 0) return null;
    if (p.wage_ceiling != null && pay > Number(p.wage_ceiling)) return null;
    if (p.wage_floor != null && pay < Number(p.wage_floor)) return null;
    if (Array.isArray(p.slabs) && p.slabs.length) {
        for (const [upper, ee, er] of p.slabs) if (upper === null || pay <= Number(upper)) return { ee: Number(ee), er: Number(er) };
        return null;
    }
    if (p.employee_rate != null) {
        const ee = Math.min(Math.round(pay * Number(p.employee_rate) * 100) / 100, p.employee_cap != null ? Number(p.employee_cap) : Infinity);
        return { ee, er: Math.round(ee * Number(p.employer_multiplier ?? 1) * 100) / 100 };
    }
    return { ee: Number(p.employee_amount || 0), er: Number(p.employer_amount || 0) };
};

/**
 * A month's pay from CTC, as the salary structure works it out: gross is CTC less all the company pays by law (owner,
 * 2026-12-20: employer PF, the PF administration and EDLI charges, employer ESI and a twelfth of the year's labour welfare
 * fund in the state, `lwf`: its rule) and, when the company keeps it inside CTC, the gratuity provision. They depend on
 * wages under the Labour Codes (the greater of the basic and the code share of gross), so a few passes settle them.
 *
 * @param {{monthly: number, basic: number, member?: boolean, cap?: boolean, gratuityInCtc?: boolean, esiOn?: boolean, disability?: boolean, lwf?: object|false|null}} input
 */
/** WholeRupees::component: to the paisa, never below 0, then half up to a whole rupee. */
export const wholeRupee = (value) => Math.round(Math.max(0, Math.round(value * 100) / 100));

const settleMonth = ({ monthly, basic, member = true, cap = true, gratuityInCtc = false, esiOn = true, disability = false, whole = true, lwfMonth = 0 }, rules = {}) => {
    const r = { ...RULE_DEFAULTS, ...rules };
    r.pf_employer_rate ??= r.pf_rate;
    // WholeRupees (payroll.whole_amounts, on by default): the gratuity provision and every component in whole rupees, so
    // gross pay (their sum, the balancing component taking up the rounding) is whole too.
    const amount = (value) => (whole ? wholeRupee(value) : value);
    // CodeWages::of: the other pay above the share p of gross is added back → max(basic, (1 − p) × gross).
    const wagesOf = (gross) => Math.max(basic, gross * (1 - r.code_share));
    const costsOn = (wages, esiAssumed) => {
        const pfWage = !member ? 0 : cap ? Math.min(wages, r.pf_ceiling) : wages;
        return {
            pf: roundBy(pfWage * r.pf_employer_rate, r.pf_round),
            charges: !member ? 0 : roundBy(Math.min(wages, r.edli_ceiling) * r.edli_rate, r.pf_round) + roundBy(pfWage * r.pf_admin_rate, r.pf_round),
            esi: esiOn && esiAssumed ? roundBy(wages * r.esi_employer, r.esi_round) : 0,
            ...(gratuityInCtc ? { gratuity: amount(wages * r.gratuity) } : {}),
        };
    };
    const esiLimit = disability ? r.esi_ceiling_disability : r.esi_ceiling;
    // Turn by turn as StructureFormulas::preview settles it: each amount taken out follows the pay it leaves; one that flips
    // between two figures keeps the higher one, so the CTC is never exceeded. ESI is settled as if covered, and dropped when
    // the wages left are above its limit. An amount kept on the way goes back to what is due when the month holds with it.
    let taken = costsOn(basic, true);
    if (gratuityInCtc) taken.gratuity = 0;
    let assumed = true;
    let tried = {};
    let kept = {};
    const left = (costs) => {
        const gross = amount(Math.max(0, Object.values(costs).reduce((rest, cost) => rest - cost, monthly) - lwfMonth));
        const wages = wagesOf(gross);
        return { gross, wages, covered: esiOn && wages > 0 && wages <= esiLimit, due: costsOn(wages, assumed) };
    };
    let month;
    for (let pass = 0; pass < 60; pass++) {
        month = left(taken);
        const due = { ...month.due };
        const open = Object.keys(due).filter((cost) => (kept[cost] ? due[cost] > taken[cost] : Math.abs(due[cost] - taken[cost]) >= (cost === 'gratuity' ? 0.01 : 0.005)));
        if (!open.length) {
            if (!assumed || month.covered) break;
            assumed = false;
            taken.esi = 0;
            tried = {};
            kept = {};
            continue;
        }
        for (const cost of open) {
            tried[cost] ??= [];
            if (kept[cost] || tried[cost].includes(due[cost])) {
                kept[cost] = true;
                due[cost] = Math.max(due[cost], taken[cost]);
            }
            tried[cost].push(taken[cost]);
            taken[cost] = due[cost];
        }
    }
    for (let givenBack = true; givenBack; ) {
        givenBack = false;
        for (const cost of Object.keys(month.due)) {
            if (taken[cost] - month.due[cost] < 0.005) continue;
            const less = { ...taken, [cost]: month.due[cost] };
            const trial = left(less);
            if (trial.covered !== month.covered || Object.keys(less).some((on) => trial.due[on] - less[on] >= 0.005)) continue;
            [taken, month, givenBack] = [less, trial, true];
        }
    }
    const { gross, wages, covered } = month;
    const pfWage = !member ? 0 : cap ? Math.min(wages, r.pf_ceiling) : wages;
    // The month's rate ÷ the rule's divisor (26), as StatutoryEngine records it (AUD-02, R1).
    const esiExempt = covered && Math.round((wages / r.esi_daily_divisor) * 100) / 100 <= r.esi_exempt_daily;

    return {
        gross, wages, esiLimit, covered, esiExempt, pfWage,
        pf: roundBy(pfWage * r.pf_rate, r.pf_round),
        pfEmployer: taken.pf, pfCharges: taken.charges, esiEmployer: covered ? taken.esi : 0,
        gratuity: gratuityInCtc ? taken.gratuity : amount(wages * r.gratuity),
        esiEmployee: covered && !esiExempt ? roundBy(wages * r.esi_employee, r.esi_round) : 0,
    };
};

/** The company's labour welfare fund for a year at this pay (StatutoryEngine::employerLwfForYear). */
export const lwfYearFor = (p, pay) => (p ? Math.round([...Array(12).keys()].reduce((sum, i) => sum + (lwfFor(p, pay, i + 1)?.er || 0), 0) * 100) / 100 : 0);

export const settleCtc = (input, rules = {}) => {
    // It starts at nothing and settles again while the pay it leaves asks for more (StructureFormulas::preview).
    for (let lwfMonth = 0; ; ) {
        const month = settleMonth({ ...input, lwfMonth }, rules);
        const lwfYear = lwfYearFor(input.lwf, month.gross);
        // Rounded up, so twelve months cover the year's share (WholeRupees::setAside).
        const unit = input.whole === false ? 100 : 1;
        const needed = Math.ceil(Math.round((lwfYear / 12) * unit * 1e4) / 1e4) / unit;
        if (needed <= lwfMonth) return { ...month, lwfMonth, lwfYear };
        lwfMonth = needed;
    }
};

/* ------------------------------------------------------------------ Income tax, PF and bonus (2026-11-29)
 * Owner, 2026-11-29: income tax, PF and statutory bonus calculators "as per latest compliance". Each mirrors the payroll
 * code it names, line for line, and reads the rule version in force (CalculatorRules::figures() → data-rules) or the
 * figures an administrator set on the page. CalculatorParityTest holds annualTax, pfMonth and bonusFor to the PHP.
 */

const round2 = (amount) => Math.round(amount * 100) / 100;

/** Tax on an income by slabs (TaxComputer::slabTax): each band's share at its rate, to the paisa. */
export const slabTax = (slabs, income) => {
    let tax = 0;
    let lower = 0;
    for (const [upper, rate] of slabs || []) {
        if (income <= lower) break;
        const portion = (upper === null ? income : Math.min(income, Number(upper))) - lower;
        tax += portion * Number(rate);
        lower = upper === null ? income : Number(upper);
    }
    return round2(tax);
};

/** The slabs for an age in a regime with age bands (TaxComputer::slabsFor): 60–79 senior, 80 and over super senior. */
export const slabsFor = (params, age) => {
    if (age != null && age >= 80 && params.slabs_super_senior) return params.slabs_super_senior;
    if (age != null && age >= 60 && params.slabs_senior) return params.slabs_senior;
    return params.slabs || [];
};

/**
 * The year's tax on a taxable income under a regime (TaxComputer::annualTax): slab tax, the rebate (with marginal relief
 * where the regime has it), surcharge (capped in the new regime, with marginal relief) and cess, rounded to the rupee.
 */
export const annualTax = (rule, regime, taxable, age = null) => {
    const p = rule[regime] || rule.new || {};
    const slabs = slabsFor(p, age);
    let tax = slabTax(slabs, taxable);

    let rebate = 0;
    if (taxable <= Number(p.rebate_income_limit ?? 0)) {
        rebate = Math.min(tax, Number(p.rebate_max ?? 0));
    } else if (p.marginal_relief) {
        const excess = taxable - Number(p.rebate_income_limit);
        if (tax > excess) rebate = tax - excess;
    }
    tax = Math.max(0, tax - rebate);

    const rateAt = (income) => {
        const rate = slab(rule.surcharge || [], income);
        return regime === 'new' && rule.surcharge_new_regime_cap != null ? Math.min(rate, Number(rule.surcharge_new_regime_cap)) : rate;
    };
    const surchargeRate = rateAt(taxable);
    let surcharge = round2(tax * surchargeRate);
    if (surcharge > 0 && rule.surcharge_marginal_relief !== false) {
        let threshold = null;
        for (const [upper] of rule.surcharge || []) if (upper !== null && taxable > Number(upper)) threshold = Number(upper);
        if (threshold !== null && surchargeRate > rateAt(threshold)) {
            const allowed = slabTax(slabs, threshold) * (1 + rateAt(threshold)) + (taxable - threshold);
            if (tax + surcharge > allowed) surcharge = round2(Math.max(0, allowed - tax));
        }
    }
    const cess = round2((tax + surcharge) * Number(rule.cess_rate ?? 0));

    return { tax, rebate, surcharge, cess, annual_tax: Math.round(tax + surcharge + cess) };
};

/**
 * A salaried person's tax for the year under a regime, worked out as payroll projects it (TaxComputer::monthlyTds):
 * employer NPS is salary and deducted under 80CCD(2) up to the regime's share of basic + DA; HRA exemption only where
 * the regime allows it (least of HRA, rent − 10% of basic + DA, 50% / 40% of basic + DA); the standard deduction;
 * professional tax in the old regime; home-loan interest only where the regime sets a limit; Chapter VI-A only for the
 * sections the regime allows, each within its limit; taxable income rounded down to ₹10.
 *
 * @param {{salary: number, basicDa?: number, hra?: number, rent?: number, metro?: boolean, pt?: number, other?: number, homeLoan?: number,
 *          npsEmployer?: number, government?: boolean, c80?: number, nps1b?: number, health?: number, healthParents?: number, parentsSenior?: boolean, otherDeductions?: number, age?: number}} input
 */
export const taxFor = (input, rule, regime) => {
    const p = rule[regime] || rule.new || {};
    const n = (v) => Math.max(0, Number(v) || 0);
    const basicDa = n(input.basicDa);
    const npsEmployer = n(input.npsEmployer);
    const gross = n(input.salary) + npsEmployer;
    const rent = n(input.rent);
    const hraExempt = p.hra_exempt && rent > 0 ? Math.max(0, Math.min(n(input.hra), rent - 0.1 * basicDa, (input.metro ? 0.5 : 0.4) * basicDa)) : 0;
    const standard = Math.min(Number(p.standard_deduction || 0), Math.max(0, gross - hraExempt));
    const pt = regime === 'old' ? n(input.pt) : 0;
    const incomeFromSalary = Math.max(0, gross - hraExempt - standard - pt);
    const other = n(input.other);
    const homeLoan = n(input.homeLoan);
    const housePropertyLoss = homeLoan > 0 && p.house_property_interest_limit != null
        ? Math.min(homeLoan, Number(p.house_property_interest_limit), p.house_property_loss_setoff_limit != null ? Number(p.house_property_loss_setoff_limit) : Infinity) : 0;

    const allowed = p.allow_chapter_via || [];
    const limits = p.limits || {};
    const age = input.age ?? null;
    const cap = (section, amount) => {
        if (amount <= 0) return 0;
        if (section === '80CCD2' && limits['80CCD2_rate'] != null) {
            // A Central or State Government employer's contribution counts up to 14% in either regime (s.124(1)(a)).
            const rate = input.government && rule.government_nps_rate != null ? Math.max(Number(limits['80CCD2_rate']), Number(rule.government_nps_rate)) : Number(limits['80CCD2_rate']);
            return round2(Math.min(amount, basicDa * rate));
        }
        const limit = limits[section];
        if (limit == null) return amount;
        if (typeof limit !== 'object') return Math.min(amount, Number(limit));
        if (section !== '80D') return Math.min(amount, Object.values(limit).filter((v) => !isNaN(Number(v))).reduce((a, b) => a + Number(b), 0));
        const selfLimit = Number(age >= 60 ? (limit.self_family_senior ?? limit.self_family ?? 0) : (limit.self_family ?? 0));
        const parentsLimit = Number(input.parentsSenior ? (limit.parents_senior ?? limit.parents ?? 0) : (limit.parents ?? 0));
        return round2(Math.min(n(input.health), selfLimit) + Math.min(n(input.healthParents), parentsLimit));
    };
    const claimed = {
        '80C': n(input.c80), '80CCD1B': n(input.nps1b), '80D': n(input.health) + n(input.healthParents), '80CCD2': npsEmployer,
        // Education-loan interest, donations and savings-bank interest, together: counted where the regime allows 80E.
        '80E': n(input.otherDeductions),
    };
    const deductions = {};
    let chapterVia = 0;
    for (const section of allowed) {
        const amount = cap(section, claimed[section] || 0);
        if (amount > 0) deductions[section] = amount;
        chapterVia += amount;
    }

    const taxable = Math.max(0, Math.floor((incomeFromSalary + other - housePropertyLoss - chapterVia) / 10) * 10);

    return { regime, gross, hraExempt, standard, pt, incomeFromSalary, other, housePropertyLoss, deductions, chapterVia, taxable, ...annualTax(rule, regime, taxable, age) };
};

export const PF_DEFAULTS = {
    employee_rate: 0.12, employer_rate: 0.12, eps_rate: 0.0833, wage_ceiling: 25000, eps_wage_ceiling: 25000,
    edli_rate: 0.005, edli_wage_ceiling: 25000, admin_rate: 0.005, round: 'nearest',
};

/** No pension (EPS) share from the month a member is 58: the whole employer share goes to the PF account. */
export const EPS_STOP_AGE = 58;

/**
 * A month's PF on wages (StatutoryEngine, EPF): employee and employer shares on the wages (restricted to the ceiling
 * when the employer does so), the pension (EPS) part of the employer's share on wages up to its ceiling, EDLI on wages up
 * to its ceiling and the administration charge — the last two the employer's cost, not credited to the member.
 */
export const pfMonth = ({ wages, cap = true, age = 30, epsMember = true }, rules = {}) => {
    const r = { ...PF_DEFAULTS, ...rules };
    const base = cap ? Math.min(wages, Number(r.wage_ceiling)) : wages;
    const employee = roundBy(base * r.employee_rate, r.round);
    const employer = roundBy(base * r.employer_rate, r.round);
    const eps = epsMember && age < EPS_STOP_AGE ? roundBy(Math.min(base, Number(r.eps_wage_ceiling)) * r.eps_rate, r.round) : 0;
    const edli = roundBy(Math.min(wages, Number(r.edli_wage_ceiling)) * r.edli_rate, r.round);
    const admin = roundBy(base * r.admin_rate, r.round);

    return { base, employee, employer, eps, epf: employer - eps, edli, admin };
};

/**
 * The PF balance at retirement: each month the employee share, any voluntary PF and the employer's PF part (its share
 * less EPS) are credited; interest is worked out on the month's running balance and credited at the year's end, as the
 * EPFO does; wages rise once a year. EPS goes to the pension fund, not the balance.
 */
export const pfProjection = ({ wages, age, retireAge, balance = 0, increase = 0, rate = 0, cap = true, vpfRate = 0, epsMember = true }, rules = {}) => {
    const months = Math.max(0, Math.round((retireAge - age) * 12));
    let running = Math.max(0, balance);
    let pay = Math.max(0, wages);
    let pending = 0;
    const totals = { employee: 0, employer: 0, eps: 0, vpf: 0, interest: 0 };
    for (let i = 0; i < months; i++) {
        if (i > 0 && i % 12 === 0) pay *= 1 + increase / 100;
        const m = pfMonth({ wages: pay, cap, age: age + i / 12, epsMember }, rules);
        const vpf = round2((pay * vpfRate) / 100);
        running += m.employee + m.epf + vpf;
        totals.employee += m.employee;
        totals.employer += m.epf;
        totals.eps += m.eps;
        totals.vpf += vpf;
        pending += (running * rate) / 1200;
        if ((i + 1) % 12 === 0 || i === months - 1) {
            running += pending;
            totals.interest += pending;
            pending = 0;
        }
    }

    return { months, balance: running, finalWages: pay, ...totals };
};

export const BONUS_DEFAULTS = {
    eligibility_ceiling: 21000, calculation_ceiling: 7000, calculation_ceiling_rule: 'max_with_minimum_wage',
    minimum_rate: 1 / 12, minimum_amount: 100, maximum_rate: 0.2, minimum_days: 30, payment_within_months: 8,
};

/**
 * Statutory bonus for a year (BonusBasis; Code on Wages, 2019 ss.26–27): eligible at wages up to the eligibility ceiling
 * with the minimum days' work; worked out on wages of at most the calculation ceiling — or the minimum wage, if higher,
 * when the rule says so; at least the minimum rate (or the minimum amount, if higher) and at most the maximum rate.
 */
export const bonusFor = ({ wages, months = 12, worked = true, rate = null, minimumWage = 0 }, rules = {}) => {
    const r = { ...BONUS_DEFAULTS, ...rules };
    const eligible = wages > 0 && wages <= Number(r.eligibility_ceiling) && worked;
    const ceiling = Number(r.calculation_ceiling) || 0;
    const cap = r.calculation_ceiling_rule === 'max_with_minimum_wage' ? Math.max(ceiling, Number(minimumWage) || 0) : ceiling;
    const monthly = cap > 0 ? Math.min(wages, cap) : wages;
    const bonusWages = round2(monthly * months);
    const minimum = Math.max(round2(bonusWages * r.minimum_rate), Number(r.minimum_amount || 0));
    const maximum = round2(bonusWages * r.maximum_rate);
    const wanted = rate == null ? minimum : round2(bonusWages * rate);
    const bonus = Math.max(minimum, Math.min(maximum, wanted));

    return { eligible, cap, raisedByMinimumWage: cap > ceiling, monthly, bonusWages, minimum, maximum, bonus };
};
