<?php

namespace App\Domain\People\Services;

use App\Domain\Assets\Models\Asset;
use App\Domain\Assets\Models\AssetAssignment;
use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Support\Storage\FileSafety;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use RuntimeException;

/**
 * An employee's photo beside their name (RMS owner's request, 2026-12-23): the asset register and the Employee 360.
 *
 * - What it is: their newest "Passport-size photograph" document (type PHOTOGRAPH, Employee::photograph) that is a picture,
 *   not rejected or replaced, its file still kept. A recruitment system hands one over with the joiner (type `photo`,
 *   RecruitmentDocuments); HR changes it on the Employee 360 (change(), a new version that replaces the earlier ones).
 * - Who sees it: whoever may open that document (EmployeeDocumentPolicy: document readers in scope, the employee for their
 *   own, a restricted type only for its roles), and the people who run assets (asset.view, asset.manage or asset.assign)
 *   for someone who holds or held an asset. The document is looked up as the reader, so a restricted type they may not
 *   see is never shown.
 * - Who changes it: whoever may upload that employee's documents (document.upload, the employee in their scope) and may
 *   see the photograph type.
 * - Served through a signed link (EmployeePhotoController) that stays the same within the hour, so a list does not fetch
 *   the pictures again on every refresh. Only JPEG or PNG content is served, judged from the file's own bytes, and always
 *   as an image to look at, never as a download.
 */
final class EmployeePhoto
{
    public const TYPE = 'PHOTOGRAPH';

    /** The file name endings a photo may have (the document types HumIQ accepts); the content is checked when served. */
    public const EXTENSIONS = ['jpg', 'jpeg', 'png'];

    /** The content that is served or taken. */
    public const MIME_TYPES = ['image/jpeg', 'image/png'];

    public function __construct(private readonly Documents $documents, private readonly DocumentAccess $access) {}

    /** The photo link, or null when there is no photo or $viewer may not see it. */
    public function url(?Employee $employee, ?User $viewer = null): ?string
    {
        $viewer ??= auth()->user();
        $photo = $employee?->photograph;
        if (! $photo instanceof EmployeeDocument || ! $viewer instanceof User) {
            return null;
        }
        // On a list of assets, everyone named holds one: the route checks that, not each row.
        if (! self::runsAssets($viewer) && ! Gate::forUser($viewer)->allows('view', $photo)) {
            return null;
        }

        // A new photo gets a new link, so a picture the browser kept is never shown in its place.
        return URL::temporarySignedRoute('employees.photo', now()->addMinutes(30)->endOfHour(), ['employee' => $employee->getKey(), 'v' => $photo->getKey()]);
    }

    public function mayOpen(User $viewer, Employee $employee, EmployeeDocument $photo): bool
    {
        return Gate::forUser($viewer)->allows('view', $photo)
            || (self::runsAssets($viewer) && (Asset::query()->where('custodian_id', $employee->getKey())->exists()
                || AssetAssignment::query()->where('employee_id', $employee->getKey())->exists()));
    }

    public function mayChange(User $viewer, Employee $employee): bool
    {
        $type = self::type();

        return $type !== null && $viewer->can('create', EmployeeDocument::class) && $viewer->can('view', $employee)
            && $this->access->isReaderAllowed($viewer, (int) $type->getKey());
    }

    /** HR's new photo: a new version of the employee's passport-size photograph, which replaces the earlier ones. */
    public function change(Employee $employee, UploadedFile $file, ?string $reason = null): EmployeeDocument
    {
        $type = self::type() ?? throw new RuntimeException('The "Passport-size photograph" document type is switched off.');
        if (! in_array(FileSafety::sniffFile((string) $file->getRealPath()), self::MIME_TYPES, true)) {
            throw new RuntimeException('Choose a JPEG or PNG picture.');
        }

        return $this->documents->store($employee, $file, $type, $type->name, reason: $reason ?: 'Photo changed', notify: false);
    }

    /** The file's content type, from its first bytes; null when it cannot be read. */
    public function contentType(EmployeeDocument $photo): ?string
    {
        $stream = Storage::disk((string) $photo->disk)->readStream((string) $photo->path);
        if (! is_resource($stream)) {
            return null;
        }
        $head = (string) fread($stream, 4096);
        fclose($stream);

        return $head === '' ? null : FileSafety::sniff($head);
    }

    public static function type(): ?DocumentType
    {
        return DocumentType::query()->where('status', 'active')->where('code', self::TYPE)->first();
    }

    public static function runsAssets(User $user): bool
    {
        return $user->can('asset.view') || $user->can('asset.manage') || $user->can('asset.assign');
    }
}
