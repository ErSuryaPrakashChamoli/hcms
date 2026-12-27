<?php

namespace App\Domain\Letters\Services;

use App\Domain\Letters\Models\Letter;
use App\Domain\Letters\Models\LetterSignatory;
use App\Domain\Letters\Models\LetterSigningRequest;
use App\Domain\Organisation\Enums\ActiveStatus;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * The signing authority a letter is sent under (owner, 2026-12-27): whoever sends it chooses the name, designation and
 * signature (when there is one), and the employee gets the letter already signed by the organisation.
 *
 * - A letter that names its authority in its own text keeps it: the text was approved with that name, so another authority
 *   means generating the letter again.
 * - What the letter's text does not print (the whole authority, or only the signature) is shown under the letter and on
 *   the signed copy, from a copy kept with the request (snapshot()).
 */
final class LetterAuthority
{
    /** The authority the letter's own text names, if any: it cannot be changed when the letter is sent. */
    public static function namedIn(Letter $letter): ?LetterSignatory
    {
        return self::printsName($letter) ? $letter->signatory : null;
    }

    /** Who signs when nobody is chosen: as the letter was sent before, else as it was generated, else the default. */
    public static function suggested(Letter $letter): ?LetterSignatory
    {
        return self::namedIn($letter)
            ?? LetterSignatory::query()->find($letter->latestSigningRequest?->letter_signatory_id)
            ?? $letter->signatory
            ?? LetterSignatory::default();
    }

    public static function resolve(Letter $letter, ?LetterSignatory $chosen): ?LetterSignatory
    {
        if ($chosen === null) {
            return self::suggested($letter);
        }
        $named = self::namedIn($letter);
        if ($named !== null && ! $named->is($chosen)) {
            throw new RuntimeException("The letter names {$named->name} as its signing authority. Generate it again to change that.");
        }
        if ($named === null && $chosen->status !== ActiveStatus::Active) {
            throw new RuntimeException('Choose an active signing authority.');
        }

        return $chosen;
    }

    /** @return array<string, mixed> the request's own copy of the authority */
    public static function snapshot(?LetterSignatory $signatory): array
    {
        if ($signatory === null) {
            return [];
        }
        $values = ['letter_signatory_id' => $signatory->id, 'signatory_name' => $signatory->name, 'signatory_designation' => $signatory->designation];
        $image = $signatory->signatureImage();
        if ($image !== null) {
            $disk = (string) config('humiq.documents.disk');
            // Named by its content: the same signature is kept once, and one replaced later stays as it was sent.
            $path = Letters::directory('signatures-sent')."/{$signatory->id}-".substr(hash('sha256', $image['bytes']), 0, 32).($image['mime'] === 'image/jpeg' ? '.jpg' : '.png');
            if (! Storage::disk($disk)->exists($path) && ! Storage::disk($disk)->put($path, $image['bytes'])) {
                throw new RuntimeException('The signature could not be stored.');
            }
            $values += ['signatory_signature_disk' => $disk, 'signatory_signature_path' => $path];
        }

        return $values;
    }

    /**
     * What prints under the letter, or null when the letter's own text has it all.
     *
     * @return array{company: string, name: string, designation: string|null, image: string|null}|null image: a data URI
     */
    public static function under(LetterSigningRequest $request): ?array
    {
        $letter = $request->letter;
        if (blank($request->signatory_name)) {
            return null;
        }
        $hasSignature = filled($request->signatory_signature_path);
        if ($request->letter_signatory_id !== null && (int) $request->letter_signatory_id === (int) $letter->letter_signatory_id
            && self::printsName($letter) && (! $hasSignature || self::printsSignature($letter))) {
            return null;
        }
        $image = null;
        if ($hasSignature) {
            $bytes = Storage::disk($request->signatory_signature_disk ?: config('humiq.documents.disk'))->get($request->signatory_signature_path)
                ?? throw new RuntimeException('The signature of the signing authority is missing.');
            $image = 'data:'.(str_ends_with((string) $request->signatory_signature_path, '.jpg') ? 'image/jpeg' : 'image/png').';base64,'.base64_encode($bytes);
        }

        return ['company' => (string) ($letter->context['company']['name'] ?? ''), 'name' => (string) $request->signatory_name,
            'designation' => $request->signatory_designation, 'image' => $image];
    }

    private static function printsName(Letter $letter): bool
    {
        return $letter->letter_signatory_id !== null && filled($letter->context['signatory']['name'] ?? null);
    }

    private static function printsSignature(Letter $letter): bool
    {
        return $letter->isDocx() ? array_key_exists('signature', $letter->context['signatory'] ?? []) : str_contains((string) $letter->body, 'class="signature"');
    }
}
