<?php

namespace App\Http\Controllers;

use App\Filament\Support\WorkspaceIdentity;
use App\Support\Storage\FileSafety;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * The logo at the top of the workspace menu (WorkspaceIdentity): the organisation's or a company's, whichever the
 * signed-in person is shown. The link names no company and no file — the person's own brand is worked out again here,
 * inside their organisation — so nobody can fetch another company's or organisation's logo through it.
 *
 * Fetches are not audited: every page of the workspace shows the logo, so an audit event each would flood the
 * organisation's audit chain with views of a picture every one of its people may see; the throttle bounds the traffic.
 */
class WorkspaceBrandLogoController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $path = WorkspaceIdentity::logoPath($request->user()) ?? abort(404);
        $bytes = (string) Storage::disk(config('humiq.documents.disk', 'local'))->get($path);
        $mime = FileSafety::sniff($bytes);
        abort_unless(in_array($mime, ['image/png', 'image/jpeg'], true), 404);

        return response($bytes, 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            // The link carries a fingerprint of the file, so a new logo gets a new link; the old one may be kept a day.
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
