<?php

namespace App\Domain\Employment\Services;

use App\Domain\Documents\Models\DocumentType;
use App\Domain\Documents\Models\EmployeeDocument;
use App\Domain\Documents\Services\Documents;
use App\Domain\Employment\Jobs\TransferRecruitmentDocuments;
use App\Domain\Employment\Models\Employee;
use App\Domain\Employment\Models\RecruitmentHandOver;
use App\Domain\Employment\Support\RecruitmentOffer;
use App\Domain\Employment\Support\RecruitmentSystemBusy;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Integration\Models\InboundEvent;
use App\Support\Http\SafeHttp;
use App\Support\Http\UnsafeOutboundUrl;
use App\Support\Storage\FileSafety;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * RMS integration: the candidate's documents a recruitment system hands over with an offer (signed links that expire).
 *
 * - queue(): each document is listed on the hand-over (type, file name, fingerprint, status) and fetched later by a queued
 *   job, never inside the event: a document that cannot be fetched never holds up the joiner.
 * - transfer(): downloads through the outbound guard (SafeHttp: public addresses only, pinned, no redirects), checks the
 *   size, the SHA-256 the recruitment system declared and the file type (FileSafety: extension allowlist and content
 *   sniffing), then stores it as the employee's document, status pending (HR verifies; nothing is verified automatically),
 *   with no notification. The file lives on the private documents disk; no public link is ever made.
 * - Salary slips and bank details are never taken (the recruitment system does not send them either); a type HumIQ does
 *   not know is refused. Problems are listed on the hand-over for HR; the links are never shown or stored outside the
 *   encrypted event payload.
 */
final class RecruitmentDocuments
{
    /** Recruitment document type => HumIQ document type code (catalogue) and the title used. */
    public const TYPES = [
        'offer_letter' => ['OFFER', 'Signed offer letter'],
        'resume' => ['OTHER', 'Résumé'],
        'id_proof' => ['OTHER_GOVT_ID', 'Identity proof'],
        'photo_id' => ['OTHER_GOVT_ID', 'Photo identity'],
        'address_proof' => ['ADDRESS_PROOF', 'Address proof'],
        'education_certificate' => ['DEGREE', 'Education certificate'],
        'experience_letter' => ['EXPERIENCE_LETTER', 'Experience letter'],
        'relieving_letter' => ['RELIEVING', 'Relieving letter'],
        // RMS owner's request (2026-12-23): the candidate's photo, kept as their passport-size photograph (EmployeePhoto).
        'photo' => ['PHOTOGRAPH', 'Passport-size photograph'],
    ];

    /**
     * What is still taken once the person has joined (RMS owner, 2026-12-30: letters verified in the recruitment system after
     * the hand-over never reached HR). Each waits for HR's verification; nothing else of the record changes.
     */
    public const AFTER_JOINING = ['offer_letter', 'id_proof', 'photo_id', 'address_proof', 'education_certificate', 'experience_letter', 'relieving_letter'];

    /** Never taken from a recruitment system, whatever it sends. */
    public const REFUSED = ['salary_slip', 'salary_slips', 'payslip', 'bank_details', 'bank_proof', 'bank_statement', 'salary_statement', 'cancelled_cheque'];

    public function __construct(private readonly Documents $documents, private readonly SafeHttp $http) {}

    /**
     * Lists the event's documents on the hand-over and fetches them after commit (only for a hand-over with an employee).
     *
     * One file may be several documents: a scan sent as both the experience and the relieving letter is kept under each.
     *
     * @param  ?list<string>  $only  the types taken, for someone who has joined; the others are left out, not refused
     */
    public function queue(RecruitmentHandOver $handOver, InboundEvent $event, RecruitmentOffer $offer, ?array $only = null): int
    {
        if ($handOver->employee_id === null || ($offer->documents === [] && $offer->documentProblems === [])) {
            return 0;
        }
        $list = (array) ($handOver->documents ?? []);
        $known = collect($list)->filter(fn ($d) => is_array($d) && filled($d['sha256'] ?? null))->map(self::key(...))->all();
        $seen = [];
        $queued = 0;
        foreach ($offer->documents as $index => $doc) {
            if ($only !== null && ! in_array($doc['type'], $only, true)) {
                continue;
            }
            $key = self::key($doc);
            if (in_array($key, $seen, true)) {
                continue; // listed twice in this event
            }
            $seen[] = $key;
            if (in_array($key, $known, true)) {
                // The same file again (a revision re-sends the offer's documents): a file already stored or refused is not
                // taken twice. One whose earlier link failed (links expire within a day) or was never used is fetched
                // through this event's fresh link: asking the recruitment system to send it again is how HR recovers it.
                foreach ($list as $i => $entry) {
                    if (filled($entry['sha256'] ?? null) && self::key($entry) === $key && in_array($entry['status'] ?? null, ['failed', 'queued'], true)) {
                        $list[$i] = array_merge($entry, ['event_id' => (int) $event->id, 'index' => $index, 'status' => 'queued', 'problem' => null]
                            + array_intersect_key($doc, array_flip(['id'])));
                        $queued++;
                    }
                }

                continue;
            }
            $known[] = $key;
            $status = in_array($doc['type'], self::REFUSED, true) ? ['status' => 'refused', 'problem' => 'Salary and bank documents are never taken from a recruitment system.']
                : (! array_key_exists($doc['type'], self::TYPES) ? ['status' => 'refused', 'problem' => "Document type '{$doc['type']}' is not one HumIQ takes."] : ['status' => 'queued']);
            // The sender's own id, declared type and size, and whether it says it verified the file: shown to HR, never trusted
            // as HumIQ's verification (the stored document stays pending until HR verifies it).
            $list[] = ['type' => $doc['type'], 'file_name' => mb_substr($doc['file_name'], 0, 191), 'sha256' => $doc['sha256'], 'event_id' => (int) $event->id, 'index' => $index]
                + array_intersect_key($doc, array_flip(['id', 'mime_type', 'size_bytes', 'source_status'])) + $status;
            $queued += $status['status'] === 'queued' ? 1 : 0;
        }
        foreach ($offer->documentProblems as $problem) {
            if ($only !== null && ! in_array($problem['type'], $only, true)) {
                continue;
            }
            $list[] = ['type' => $problem['type'], 'file_name' => null, 'sha256' => null, 'event_id' => (int) $event->id, 'status' => 'refused', 'problem' => $problem['problem']];
        }
        $handOver->forceFill(['documents' => array_slice($list, -100)])->save();
        if ($queued > 0) {
            $tenantId = (int) $handOver->tenant_id;
            $id = (int) $handOver->id;
            DB::afterCommit(fn () => TransferRecruitmentDocuments::dispatch($tenantId, $id));
        }

        return $queued;
    }

    /**
     * Fetches every queued document of the hand-over.
     *
     * @param  bool  $isLastTry  false: a document the recruitment system could not send just now stays queued (`again`)
     * @return array{stored: int, failed: int, again: int}
     */
    public function transfer(RecruitmentHandOver $handOver, bool $isLastTry = true): array
    {
        $out = ['stored' => 0, 'failed' => 0, 'again' => 0];
        $employee = AccessScope::withoutScoping(fn () => Employee::query()->find($handOver->employee_id));
        if ($employee === null) {
            return $out;
        }
        $system = $handOver->system()->first();
        $list = (array) ($handOver->documents ?? []);
        $payloads = [];
        foreach ($list as $i => $entry) {
            if (($entry['status'] ?? null) !== 'queued') {
                continue;
            }
            $eventId = (int) ($entry['event_id'] ?? 0);
            $payloads[$eventId] ??= InboundEvent::query()->whereKey($eventId)->value('payload');
            $url = self::urlFor($payloads[$eventId], $entry);
            try {
                if ($url === null) {
                    throw new RuntimeException('The link is no longer available (the event payload was purged). Ask the recruitment system to send the offer again, or upload the file by hand.');
                }
                $document = $this->fetchAndStore($employee, $entry, $url, (string) ($system?->name ?? 'the recruitment system'));
                $list[$i] = array_merge($entry, ['status' => 'stored', 'document_id' => (int) $document->id, 'problem' => null, 'at' => now()->toIso8601String()]);
                $out['stored']++;
            } catch (Throwable $e) {
                $isTriedAgain = ! $isLastTry && ($e instanceof ConnectionException || $e instanceof RecruitmentSystemBusy);
                $list[$i] = array_merge($entry, ['status' => $isTriedAgain ? 'queued' : 'failed', 'problem' => Str::limit(self::safeMessage($e, $url), 250), 'at' => now()->toIso8601String()]);
                $out[$isTriedAgain ? 'again' : 'failed']++;
            }
            $handOver->forceFill(['documents' => $list])->save();
        }

        return $out;
    }

    /**
     * The documents recruitment sent that are not on file: what each is and why.
     *
     * @return list<array{document: string, problem: string, fetchable: bool}>
     */
    public function notReceived(RecruitmentHandOver $handOver): array
    {
        return collect((array) ($handOver->documents ?? []))
            ->filter(fn ($d) => is_array($d) && (in_array($d['status'] ?? null, ['failed', 'refused'], true) || (($d['status'] ?? null) === 'queued' && filled($d['problem'] ?? null))))
            ->map(fn (array $d) => ['document' => self::TYPES[$d['type'] ?? ''][1] ?? Str::headline((string) ($d['type'] ?? 'Document')),
                'problem' => (string) ($d['problem'] ?? ''), 'fetchable' => $d['status'] === 'failed'])->values()->all();
    }

    /** HR: fetch the failed documents again (the recruitment system's links expire within a day). */
    public function retry(RecruitmentHandOver $handOver): int
    {
        $list = (array) ($handOver->documents ?? []);
        $count = 0;
        foreach ($list as $i => $entry) {
            if (($entry['status'] ?? null) === 'failed') {
                $list[$i]['status'] = 'queued';
                $count++;
            }
        }
        if ($count > 0) {
            $handOver->forceFill(['documents' => $list])->save();
            TransferRecruitmentDocuments::dispatch((int) $handOver->tenant_id, (int) $handOver->id);
        }

        return $count;
    }

    /** @param  array<string, mixed>  $entry */
    private function fetchAndStore(Employee $employee, array $entry, string $url, string $systemName): EmployeeDocument
    {
        $maxBytes = 1024 * (int) config('humiq.documents.max_kb', 10240);
        $response = $this->http->to($url)->timeout(30)->withHeaders(['Accept' => '*/*', 'User-Agent' => 'HumIQ-Integrations/1.0'])->get($url);
        if ($response->status() === 429 || $response->serverError()) {
            throw new RecruitmentSystemBusy('The recruitment system answered HTTP '.$response->status().' (try again later).');
        }
        if (! $response->successful()) {
            throw new RuntimeException('The recruitment system answered HTTP '.$response->status().match ($response->status()) {
                410 => ' (the file was changed or removed there after the hand-over: ask for it again).',
                403, 404 => ' (the link expired or is not valid: fetch again, or ask for the file again).',
                default => ' (try again later).',
            });
        }
        $declared = (int) $response->header('Content-Length');
        if ($declared > $maxBytes) {
            throw new RuntimeException('The file is too large.');
        }
        $body = $response->body();
        if (strlen($body) === 0 || strlen($body) > $maxBytes) {
            throw new RuntimeException(strlen($body) === 0 ? 'The file is empty.' : 'The file is too large.');
        }
        if (! hash_equals((string) $entry['sha256'], hash('sha256', $body))) {
            throw new RuntimeException('The file does not match the fingerprint (SHA-256) the recruitment system declared.');
        }
        $name = self::fileName((string) $entry['file_name']);
        FileSafety::assertAllowed($name, strlen($body), FileSafety::sniff($body));

        $tmp = tempnam(sys_get_temp_dir(), 'rms-doc-');
        file_put_contents($tmp, $body);
        try {
            [$code, $title] = self::TYPES[$entry['type']];
            $type = self::typeFor($code);

            return $this->documents->store($employee, new UploadedFile($tmp, $name, FileSafety::sniff($body), null, true), $type, $title,
                reason: "Received from {$systemName}", supersede: false, notify: false, origin: ['source' => 'rms', 'reference' => $entry['id'] ?? null]);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * The organisation's document type of this code. One it never had (an organisation older than the type) is added as
     * delivered, so the file is not left without a type; one it switched off stays off.
     */
    private static function typeFor(string $code): ?DocumentType
    {
        $type = DocumentType::query()->where('code', $code)->first();
        if ($type === null && ($row = collect((array) config('humiq.documents.defaults', []))->firstWhere('code', $code)) !== null) {
            $type = DocumentType::query()->firstOrCreate(['code' => $code], $row)->refresh();
        }

        return $type?->getRawOriginal('status') === 'active' ? $type : null;
    }

    /** A document is known by its content and by what the sender says it is. @param  array<string, mixed>  $doc */
    private static function key(array $doc): string
    {
        return ($doc['type'] ?? '').'|'.($doc['sha256'] ?? '');
    }

    /** The link of a listed document, read from the (encrypted) event payload; matched by fingerprint, its own type first. */
    private static function urlFor(mixed $payload, array $entry): ?string
    {
        if (! is_array($payload)) {
            return null;
        }
        $links = array_filter((array) ($payload['documents'] ?? []), fn ($doc) => is_array($doc) && is_string($doc['url'] ?? null)
            && strtolower((string) ($doc['sha256'] ?? '')) === $entry['sha256']);
        // The same file under two types has two links: the sender sees by them which of the two arrived.
        $own = array_filter($links, fn (array $doc) => is_string($doc['type'] ?? null) && mb_strtolower(trim($doc['type'])) === $entry['type']);
        $link = array_first($own) ?? array_first($links);

        return $link === null ? null : trim($link['url']);
    }

    private static function fileName(string $name): string
    {
        $clean = trim(preg_replace('/[^\pL\pN ._()-]+/u', '_', basename(str_replace('\\', '/', $name))) ?? '', ' .');

        return $clean === '' ? 'document' : mb_substr($clean, 0, 150);
    }

    /** Never the link itself: links carry signatures. */
    private static function safeMessage(Throwable $e, ?string $url): string
    {
        $message = $e instanceof UnsafeOutboundUrl ? 'Blocked: '.$e->getMessage() : $e->getMessage();

        return $url === null ? $message : str_replace($url, SafeHttp::redact($url), $message);
    }
}
