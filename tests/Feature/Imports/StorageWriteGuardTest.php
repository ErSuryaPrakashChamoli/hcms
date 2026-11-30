<?php

use App\Domain\Employment\Imports\EmployeeImport;
use App\Domain\Employment\Imports\EmployeeImports;
use App\Domain\Platform\Services\FeatureFlags;
use App\Filament\Pages\MasterImport;
use App\Support\Storage\StorageWritability;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/*
 * 2026-11-30, production: Data import → Master uploads → Employees showed the server-error page,
 * "Unable to create a directory at …/storage/app/private/tenants/2/imports": the tenant's folder had been made by
 * another system account (0700) and the web server could not write into it. The upload now stops with a notice.
 */

beforeEach(function () {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root writes into any folder, so a closed folder cannot be reproduced.');
    }
    Storage::fake('local');
    config(['peopleos.documents.disk' => 'local', 'peopleos.imports.workbooks.queue' => false]);
    $this->tenant = provisionTenant();
    actAsTenant($this->tenant);
    $this->actingAs(tenantUser($this->tenant, ['*']));
    app(FeatureFlags::class)->setForTenant($this->tenant, EmployeeImports::FEATURE, true, platformAdmin(), 'Data migration agreed');

    // The tenant's folder, made by "another account": the web server may read it but not create anything in it.
    $this->closed = Storage::disk('local')->path('tenants/'.$this->tenant->id);
    mkdir($this->closed, 0700, true);
    chmod($this->closed, 0500);
});

afterEach(function () {
    if (isset($this->closed) && is_dir($this->closed)) {
        chmod($this->closed, 0700);
    }
});

it('stops an upload the server cannot store with a notice instead of the server-error page', function () {
    $local = tempnam(sys_get_temp_dir(), 'up').'.xlsx';
    $writer = new Writer;
    $writer->openToFile($local);
    $writer->getCurrentSheet()->setName('Employees');
    $writer->addRow(Row::fromValues(['Employee code', 'First name']));
    $writer->close();

    Livewire::test(MasterImport::class, ['workbook' => 'employees'])
        ->fillForm(['mode' => 'new', 'file' => UploadedFile::fake()->createWithContent('employees.xlsx', file_get_contents($local))])
        ->call('uploadAndCheck')
        ->assertOk()
        ->assertNoRedirect()
        ->assertNotified('The file could not be saved');

    expect(EmployeeImport::query()->count())->toBe(0);
});

it('names the storage folders the application cannot write', function () {
    $root = Storage::disk('local')->path('');

    expect(StorageWritability::closed(root: $root))->toBe(['storage/'.substr($this->closed, strlen(rtrim(storage_path(), '/').'/'))]);

    chmod($this->closed, 0700);
    expect(StorageWritability::closed(root: $root))->toBe([]);
});
