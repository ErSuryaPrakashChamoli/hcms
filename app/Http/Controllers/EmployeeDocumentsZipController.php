<?php

namespace App\Http\Controllers;

use App\Domain\Documents\Services\EmployeeDocumentDownloads;
use App\Domain\Employment\Models\Employee;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Owner, 2026-12-30: "Download all documents" while checking a joiner, and on the employee's Documents list: one zip, at once.
 * Signed link → the full protected chain → the reader's access scope and rights → one audit entry per document.
 */
class EmployeeDocumentsZipController extends Controller
{
    public function __invoke(Request $request, int $employee, EmployeeDocumentDownloads $downloads): BinaryFileResponse
    {
        abort_unless($request->hasValidSignature(), 403);
        $record = Employee::query()->with('person')->findOrFail($employee);
        try {
            $file = $downloads->now($request->user(), $record);
        } catch (RuntimeException $e) {
            abort(403, $e->getMessage());
        }

        return response()->download($file['path'], $file['name'], ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
