<?php

namespace App\Http\Controllers;

use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Scopes\RestrictedDocumentScope;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Documents\Services\Documents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Authenticated request -> authorisation -> signed URL -> secure download (§83). */
class DocumentDownloadController extends Controller
{
    public function __invoke(Request $request, int $document, Documents $documents, DocumentAccess $access): StreamedResponse
    {
        abort_unless($request->hasValidSignature(), 403);

        // Resolved here, after ResolveTenant, so ids from other tenants fail closed. Documents governance: looked up past the
        // restricted-type scope (the access scope still applies), so an attempt on a restricted document is refused and
        // audited instead of passing as "not found"; a platform operator, whom the policy never asks, is refused here too.
        $document = EmployeeDocument::query()->withoutGlobalScope(RestrictedDocumentScope::class)->findOrFail($document);
        $purpose = (string) $request->query('purpose', 'download');
        if (! $access->allows($request->user(), $document)) {
            $access->recordDenied($request->user(), $document, $purpose);
            abort(403);
        }
        Gate::authorize('view', $document);
        // Retention deleted the file: the record stays, there is nothing to serve.
        abort_if($document->file_deleted_at !== null, 404);

        // Shown on the page (Documents::previewUrl): only what a browser shows by itself. Anything else is saved to the
        // person's computer, so it is recorded as the download it is.
        $withPassword = $documents->opensWithPassword($document, $request->user());
        $shownAs = $purpose === 'preview' && ! $withPassword ? Documents::shownAs($document) : null;
        if ($purpose === 'preview' && $shownAs === null) {
            $purpose = 'download';
        }

        $documents->recordAccess($document, $purpose);

        // The employee's own signed letter opens with their password (LetterAcceptance).
        if ($withPassword) {
            $content = $documents->withPassword($document);

            return response()->streamDownload(fn () => print ($content), $document->original_name, ['Content-Type' => 'application/pdf']);
        }

        if ($shownAs !== null) {
            return Storage::disk($document->disk)->response($document->path, $document->original_name, ['Content-Type' => $shownAs, 'X-Content-Type-Options' => 'nosniff']);
        }

        return Storage::disk($document->disk)->download($document->path, $document->original_name);
    }
}
