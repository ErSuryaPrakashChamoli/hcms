<?php

namespace App\Http\Controllers;

use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\People\Services\EmployeePhoto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * An employee's photo (EmployeePhoto). Signed link → the workspace's session checks → tenant → the reader's access scope →
 * whoever may open the photograph document, or the people who run assets for someone who holds or held an asset → JPEG or
 * PNG content only, shown as an image. Recorded like any preview of a document (Documents::recordAccess: audited when its
 * type is sensitive).
 */
class EmployeePhotoController extends Controller
{
    public function __invoke(Request $request, int $employee, EmployeePhoto $photos, Documents $documents): StreamedResponse
    {
        abort_unless($request->hasValidSignature(), 403);
        // Resolved after ResolveTenant and within the reader's access scope: another organisation's employee, or one the
        // reader may not see, is not found. The photograph is looked up as the reader too (restricted types).
        $record = Employee::query()->with('photograph')->findOrFail($employee);
        $photo = $record->photograph;
        $user = $request->user();
        abort_unless($photo !== null && $user instanceof User && $photos->mayOpen($user, $record, $photo), 403);

        abort_unless(Storage::disk((string) $photo->disk)->exists((string) $photo->path), 404);
        $type = $photos->contentType($photo);
        abort_unless(in_array($type, EmployeePhoto::MIME_TYPES, true), 404);

        $documents->recordAccess($photo, 'photo');

        return Storage::disk((string) $photo->disk)->response((string) $photo->path, 'photo.'.pathinfo((string) $photo->path, PATHINFO_EXTENSION), [
            'Content-Type' => $type,
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
