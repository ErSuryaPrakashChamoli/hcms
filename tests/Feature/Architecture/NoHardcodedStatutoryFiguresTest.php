<?php

/*
| Closure (capability row "Avoid unnecessary hardcoding"): the figures that change with the law or with each organisation
| — statutory rates, wage ceilings, caps and tax slabs — live in versioned compliance rules and configuration, never in the
| calculation code. This scans every payroll, tax, compliance and compensation service for the figures Indian payroll
| uses (PF 12 % / 15,000 / 1,800; ESI 0.75 % / 3.25 % / 21,000; bonus 8.33 % / 7,000; gratuity 4.81 %; slab limits),
| so a figure typed into the code fails here. Help examples and the sample payslip are the two documented exceptions.
*/

it('keeps statutory rates, ceilings and slabs out of the calculation code', function () {
    $folders = ['Domain/Payroll/Services', 'Domain/Payroll/Support', 'Domain/Payroll/Jobs', 'Domain/Tax', 'Domain/Compliance/Services', 'Domain/Compliance/Support',
        'Domain/ComplianceReports', 'Domain/Compensation/Services', 'Domain/Compensation/Support'];
    $exceptions = [
        'Domain/Payroll/Support/FormulaVariables.php',   // worked examples shown in the formula help
        'Domain/Payroll/Services/PayslipDesigns.php',    // the sample payslip a design previews with
        'Domain/Compensation/Support/PlainEnglishRules.php', // the plain-English examples it explains
    ];
    $figures = '/(?<![\w.])(0\.(12|0075|0325|0833|0481|0367|0175)|(15000|21000|7000|1800|250000|300000|400000|500000|700000|800000|1000000|1200000|1500000)(\.0+)?)(?![\w.])/';

    $files = collect($folders)->flatMap(fn (string $folder) => collect(new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path($folder), FilesystemIterator::SKIP_DOTS)))
        ->filter(fn (SplFileInfo $f) => $f->getExtension() === 'php')->map(fn (SplFileInfo $f) => $f->getPathname()))
        ->reject(fn (string $path) => in_array(str_replace(app_path().'/', '', $path), $exceptions, true))->values();
    expect($files->count())->toBeGreaterThan(100);

    $hits = $files->flatMap(function (string $path) use ($figures) {
        $code = collect(token_get_all(file_get_contents($path)))
            ->reject(fn ($token) => is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true))
            ->map(fn ($token) => is_array($token) ? $token[1] : $token)->implode('');
        // Queue settings are seconds and counts, not law (a job's `$timeout = 1800` is half an hour, not the PF cap).
        $code = (string) preg_replace('/\$(timeout|backoff|retryAfter|uniqueFor|tries|maxExceptions)\s*=\s*[^;]+;/', '', $code);

        return preg_match_all($figures, $code, $m) ? [str_replace(app_path().'/', '', $path).': '.implode(', ', array_unique($m[0]))] : [];
    })->values()->all();

    expect($hits)->toBe([]);
});

it('keeps the statutory figures in the India rule pack the calculation reads', function () {
    // database/data/compliance/in.php is synced into versioned compliance rules (humiq:compliance:sync); the engine reads
    // them through ComplianceRule::param().
    $pack = file_get_contents(database_path('data/compliance/in.php'));
    foreach (["'wage_ceiling'", "'eps_wage_ceiling'", "'edli_wage_ceiling'", '15000', '21000'] as $figure) {
        expect($pack)->toContain($figure);
    }
});
