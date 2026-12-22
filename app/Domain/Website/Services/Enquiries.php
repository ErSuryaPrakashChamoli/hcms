<?php

namespace App\Domain\Website\Services;

use App\Domain\Audit\Enums\AuditAction;
use App\Domain\Audit\Services\AuditRecorder;
use App\Domain\Identity\Models\User;
use App\Domain\Website\Enums\EnquiryStatus;
use App\Domain\Website\Models\WebsiteEnquiry;
use App\Support\Csv\SpreadsheetCell;
use App\Support\Tenancy\ViewerClock;
use Illuminate\Support\Collection;

/**
 * "Talk to sales" submissions from the public website. Visitors are anonymous: the route is rate-limited, a hidden
 * field catches simple bots, and the address is stored only as a keyed hash. Operators work the list in
 * Platform → Public website → Enquiries.
 */
final class Enquiries
{
    public const TEAM_SIZES = ['1-50' => '1–50', '51-200' => '51–200', '201-500' => '201–500', '501-1000' => '501–1,000', '1000+' => 'More than 1,000'];

    public function __construct(private readonly AuditRecorder $audit) {}

    /** @param array<string, mixed> $data validated input */
    public function submit(array $data, ?string $ip, ?string $path): WebsiteEnquiry
    {
        return WebsiteEnquiry::query()->create([
            'name' => mb_substr(trim((string) $data['name']), 0, 120),
            'email' => mb_strtolower(trim((string) $data['email'])),
            'company' => filled($data['company'] ?? null) ? mb_substr(trim((string) $data['company']), 0, 160) : null,
            'phone' => filled($data['phone'] ?? null) ? mb_substr(trim((string) $data['phone']), 0, 40) : null,
            'phone_verified_at' => ($data['phone_verified'] ?? false) === true ? now() : null,
            'team_size' => array_key_exists((string) ($data['team_size'] ?? ''), self::TEAM_SIZES) ? (string) $data['team_size'] : null,
            'interest' => filled($data['interest'] ?? null) ? mb_substr(trim((string) $data['interest']), 0, 64) : null,
            'message' => filled($data['message'] ?? null) ? mb_substr(trim((string) $data['message']), 0, 2000) : null,
            'source_path' => $path !== null ? mb_substr($path, 0, 190) : null,
            'attribution' => is_array($data['attribution'] ?? null) && $data['attribution'] !== [] ? $data['attribution'] : null,
            'status' => EnquiryStatus::New,
            'ip_hash' => $ip !== null ? hash_hmac('sha256', $ip, (string) config('app.key')) : null,
        ]);
    }

    /** Where a lead came from, as the contact form's hidden field sends it (site.js): only these keys are kept. */
    public const ATTRIBUTION = [
        'utm_source' => 'Source', 'utm_medium' => 'Medium', 'utm_campaign' => 'Campaign', 'utm_term' => 'Term', 'utm_content' => 'Content',
        'gclid' => 'Google Ads click', 'fbclid' => 'Meta click', 'msclkid' => 'Microsoft Ads click', 'li_fat_id' => 'LinkedIn click',
        'referrer' => 'Came from', 'landing' => 'First page', 'first_seen' => 'First visit',
    ];

    /**
     * The attribution JSON from the form, reduced to known keys and short plain values.
     *
     * @return array<string, string>
     */
    public static function attribution(?string $json): array
    {
        $data = json_decode((string) $json, true);
        if (! is_array($data)) {
            return [];
        }
        $out = [];
        foreach (array_keys(self::ATTRIBUTION) as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value) && ($value = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $value) ?? '')) !== '') {
                $out[$key] = mb_substr($value, 0, $key === 'referrer' || $key === 'landing' ? 300 : 150);
            }
        }

        return $out;
    }

    /** One line for the editor: "google / cpc · spring-launch". */
    public static function attributionSummary(?array $attribution): ?string
    {
        if (empty($attribution)) {
            return null;
        }
        $source = trim(($attribution['utm_source'] ?? '').(isset($attribution['utm_medium']) ? ' / '.$attribution['utm_medium'] : ''), ' /');
        if ($source === '') {
            $source = match (true) {
                isset($attribution['gclid']) => 'Google Ads',
                isset($attribution['fbclid']) => 'Meta ads',
                isset($attribution['msclkid']) => 'Microsoft Ads',
                isset($attribution['li_fat_id']) => 'LinkedIn ads',
                isset($attribution['referrer']) => (string) (parse_url((string) $attribution['referrer'], PHP_URL_HOST) ?: 'Referral'),
                default => 'Direct',
            };
        }

        return $source.(isset($attribution['utm_campaign']) ? ' · '.$attribution['utm_campaign'] : '');
    }

    /** The enquiries as CSV for a spreadsheet or CRM (text cells guarded against formulas). */
    public function csv(?EnquiryStatus $status, User $actor): string
    {
        $rows = WebsiteEnquiry::query()->when($status !== null, fn ($q) => $q->where('status', $status->value))->orderByDesc('created_at')->get();
        $out = fopen('php://temp', 'r+');
        fputcsv($out, ['Received', 'Status', 'Name', 'E-mail', 'Company', 'Mobile', 'Mobile verified', 'Team size', 'Interest', 'Message', 'Sent from page', ...array_values(self::ATTRIBUTION)]);
        foreach ($rows as $e) {
            fputcsv($out, SpreadsheetCell::row([
                ViewerClock::at($e->created_at)?->format('Y-m-d H:i'), $e->status?->label(), $e->name, $e->email, $e->company, $e->phone,
                $e->phone_verified_at ? 'Yes' : 'No', self::TEAM_SIZES[$e->team_size] ?? $e->team_size, $e->interest, $e->message, $e->source_path,
                ...array_map(fn ($key) => $e->attribution[$key] ?? null, array_keys(self::ATTRIBUTION)),
            ]));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        $this->audit->record(AuditAction::Export, 'website', null, [], null, entityLabel: 'Website enquiries', actor: $actor,
            metadata: ['status' => $status?->value ?? 'all', 'rows' => $rows->count()], platform: true);

        return $csv;
    }

    public function setStatus(WebsiteEnquiry $enquiry, EnquiryStatus $status, User $actor): void
    {
        $before = $enquiry->status;
        $enquiry->forceFill(['status' => $status, 'handled_by' => $actor->id, 'handled_at' => now()])->save();
        $this->audit->record(AuditAction::StatusChange, 'website', null, [], null, entityLabel: "Website enquiry #{$enquiry->id}", actor: $actor,
            metadata: ['enquiry_id' => $enquiry->id, 'from' => $before?->value, 'to' => $status->value], platform: true);
    }

    /**
     * Erase one enquiry for good, e.g. when the person asks for their details to be deleted (Privacy Policy, "Deletion and
     * account closure"; DPDP Act s.12). The audit keeps only the enquiry's number and the reason, never the person's details.
     */
    public function erase(WebsiteEnquiry $enquiry, string $reason, User $actor): void
    {
        $id = $enquiry->id;
        $enquiry->delete();
        $this->audit->record(AuditAction::Delete, 'website', null, [], null, entityLabel: "Website enquiry #{$id}", actor: $actor,
            metadata: ['enquiry_id' => $id, 'reason' => mb_substr(trim($reason), 0, 300)], platform: true);
    }

    /** @return Collection<int, WebsiteEnquiry> */
    public function list(?EnquiryStatus $status = null, int $limit = 100): Collection
    {
        return WebsiteEnquiry::query()->with('handler')
            ->when($status !== null, fn ($q) => $q->where('status', $status->value))
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get();
    }

    public function newCount(): int
    {
        return WebsiteEnquiry::query()->where('status', EnquiryStatus::New->value)->count();
    }
}
