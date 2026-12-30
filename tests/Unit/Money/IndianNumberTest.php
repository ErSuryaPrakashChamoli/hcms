<?php

use App\Support\Money\IndianNumber;

it('groups in lakhs and crores', function (float|int|null $number, int $decimals, string $shown) {
    expect(IndianNumber::format($number, $decimals))->toBe($shown);
})->with([
    [1130386, 2, '11,30,386.00'], [0, 2, '0.00'], [999, 0, '999'], [1000, 0, '1,000'], [99999.995, 2, '1,00,000.00'],
    [100000, 0, '1,00,000'], [12345678.9, 1, '1,23,45,678.9'], [1000000000, 0, '1,00,00,00,000'],
    [-1130386.5, 2, '-11,30,386.50'], [-0.001, 2, number_format(-0.001, 2) === '-0.00' ? '-0.00' : '0.00'], [null, 0, '0'], [0.5, 0, '1'],
]);

it('keeps thousands for another currency and in what a download is built from', function () {
    expect(IndianNumber::format(1130386, 2, 'INR'))->toBe('11,30,386.00')
        ->and(IndianNumber::format(1130386, 2, 'USD'))->toBe('1,130,386.00')
        ->and(IndianNumber::forDownload(fn () => IndianNumber::format(1130386, 2)))->toBe('1,130,386.00')
        ->and(IndianNumber::format(1130386, 2))->toBe('11,30,386.00');

    expect(fn () => IndianNumber::forDownload(fn () => throw new RuntimeException('stopped')))->toThrow(RuntimeException::class);
    expect(IndianNumber::format(1130386))->toBe('11,30,386');
});

it('leaves no screen on the 1,130,386 grouping', function () {
    // Built for a file, a letter or a print page, or another currency's own fallback: these keep the older grouping.
    $kept = ['app/Support/Money/IndianNumber.php', 'app/Domain/Letters/', 'app/Domain/Expense/Services/ExpenseCoverLetters.php', 'app/Domain/Exit/Services/SettlementStatements.php',
        'app/Domain/Enterprise/Services/CountryPacks.php', 'app/Domain/Payroll/Services/PayslipDesigns.php', 'app/Filament/Support/Compensation/SalaryFormat.php',
        'resources/views/compliance/', 'resources/views/expense/report-print.blade.php'];
    $root = dirname(__DIR__, 3).'/';
    $found = [];
    foreach (['app', 'resources/views'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.$folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($root));
            if (! str_ends_with($path, '.php') || array_filter($kept, fn (string $k) => str_starts_with($path, $k)) !== []) {
                continue;
            }
            foreach (file($file->getPathname()) as $n => $line) {
                if (str_contains((string) preg_replace("/number_format\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*, '\.', ''\)/", '', $line), 'number_format(')) {
                    $found[] = $path.':'.($n + 1);
                }
            }
        }
    }
    expect($found)->toBe([]);
});
