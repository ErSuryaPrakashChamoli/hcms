<?php

namespace App\Domain\Documents\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Documents\Services\DocumentAccess;
use App\Domain\Identity\Models\Role;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Domain\People\Models\PersonIdentityDocument;
use App\Support\Tenancy\BelongsToTenant;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

#[Fillable(['tenant_id', 'name', 'code', 'category', 'requires_expiry', 'mandatory_for_onboarding', 'sample_path', 'sample_instructions', 'employee_can_view', 'employee_can_upload', 'mandatory_for_employee', 'expiry_alert_days', 'linked_field', 'required_with_field', 'status', 'access_restricted', 'access_role_ids', 'retention_basis', 'retention_months', 'retention_action'])]
class DocumentType extends Model
{
    use Auditable, BelongsToTenant;

    /** HROne setup parity CA-4: defaults keep today's behaviour (employees see their documents; only HR uploads). */
    protected $attributes = ['employee_can_view' => true, 'employee_can_upload' => false, 'mandatory_for_employee' => false, 'required_with_field' => false, 'access_restricted' => false];

    /** Documents governance: what a retention rule counts from, and what it does once the months have passed. */
    public const RETENTION_BASES = ['expiry' => 'After expiry', 'superseded' => 'After a newer version', 'upload' => 'After upload'];

    public const RETENTION_ACTIONS = ['archive' => 'Archive', 'delete_file' => 'Delete the file, keep the record'];

    public const RETENTION_MAX_MONTHS = 1200;

    protected static function booted(): void
    {
        static::saving(function (DocumentType $type): void {
            $field = $type->getAttributes()['linked_field'] ?? null;
            if ($field !== null && ! array_key_exists($field, self::linkedFields())) {
                throw new \RuntimeException('Unknown profile field for a document type.');
            }
            if ($field === null) {
                $type->required_with_field = false;
            }
            self::normaliseGovernance($type);
        });
        // Documents governance: who may see the type's documents is read once per request; a change applies at once.
        static::saved(fn () => app(DocumentAccess::class)->forget());
        static::deleted(fn () => app(DocumentAccess::class)->forget());
        // A replaced sample file is removed from storage (only this organisation's sample folder).
        static::updated(function (DocumentType $type): void {
            $old = $type->getRawOriginal('sample_path');
            if ($type->wasChanged('sample_path') && filled($old) && str_starts_with((string) $old, self::sampleDirectory().'/')) {
                Storage::disk(config('humiq.documents.disk', 'local'))->delete((string) $old);
            }
        });
    }

    /**
     * The profile fields a document type can support (CA-4): the statutory identifiers, bank account and address
     * (humiq.documents.linked_fields), and every kind of government ID on the person (PersonIdentityDocument::kinds()).
     *
     * @return array<string, string>
     */
    public static function linkedFields(): array
    {
        return (array) config('humiq.documents.linked_fields', []) + PersonIdentityDocument::kinds();
    }

    /**
     * The active document type that holds the copy of a profile field (its linked type, else the type with that code),
     * for uploads made beside the field (a government ID's copy, a PAN card).
     */
    public static function forField(string $field, ?string $code = null): ?self
    {
        return self::query()->where('status', 'active')->where('linked_field', $field)->orderBy('id')->first()
            ?? ($code === null ? null : self::query()->where('status', 'active')->where('code', $code)->first());
    }

    /**
     * Document types for a picker, grouped by category in the configured order ("Identity", "Education", …) and by name
     * inside each, so a long list (10th marksheet to doctorate, every government ID) stays easy to scan and search.
     *
     * @param  iterable<self>  $types
     * @return array<string, array<int, string>>
     */
    public static function grouped(iterable $types): array
    {
        $categories = (array) config('humiq.documents.categories', []);
        $groups = [];
        foreach ($types as $type) {
            $groups[(string) ($categories[$type->category] ?? ucfirst((string) ($type->category ?: 'other')))][(int) $type->id] = (string) $type->name;
        }
        $order = array_flip(array_values($categories));
        uksort($groups, fn (string $a, string $b) => [$order[$a] ?? PHP_INT_MAX, $a] <=> [$order[$b] ?? PHP_INT_MAX, $b]);
        foreach ($groups as &$names) {
            asort($names, SORT_NATURAL | SORT_FLAG_CASE);
        }

        return $groups;
    }

    /** Where document type samples are kept on the documents disk (private; served through the authorised file route). */
    public static function sampleDirectory(): string
    {
        return 'tenants/'.app(TenantContext::class)->id().'/document-types';
    }

    protected function casts(): array
    {
        return [
            'requires_expiry' => 'boolean',
            'mandatory_for_onboarding' => 'boolean',
            'employee_can_view' => 'boolean',
            'employee_can_upload' => 'boolean',
            'mandatory_for_employee' => 'boolean',
            'expiry_alert_days' => 'integer',
            'required_with_field' => 'boolean',
            'status' => ActiveStatus::class,
            'access_restricted' => 'boolean',
            'access_role_ids' => 'array',
            'retention_months' => 'integer',
        ];
    }

    public function auditModule(): string
    {
        return 'documents';
    }

    public function auditLabel(): string
    {
        return "{$this->name} ({$this->code})";
    }

    public function isSensitive(): bool
    {
        return in_array($this->category, config('humiq.documents.sensitive_categories', []), true);
    }

    public function hasRetentionRule(): bool
    {
        return $this->retention_basis !== null;
    }

    /** "Archive 24 months after expiry": the rule in words (null without one). */
    public function retentionSummary(): ?string
    {
        if (! $this->hasRetentionRule()) {
            return null;
        }
        $months = (int) $this->retention_months;
        $after = ['expiry' => 'after expiry', 'superseded' => 'after a newer version', 'upload' => 'after upload'][$this->retention_basis] ?? '';

        return ($this->retention_action === 'delete_file' ? 'Delete file' : 'Archive').' '.$months.' '.($months === 1 ? 'month' : 'months').' '.$after;
    }

    /**
     * A restricted type names at least one of the organisation's roles (otherwise no reader could ever open its documents);
     * an open type names none. A retention rule has a known basis, 1 to RETENTION_MAX_MONTHS months and a known action;
     * without a basis it has neither (keep forever).
     */
    private static function normaliseGovernance(self $type): void
    {
        $fields = ['access_restricted', 'access_role_ids', 'retention_basis', 'retention_months', 'retention_action'];
        if ($type->exists && ! $type->isDirty($fields)) {
            return;
        }
        foreach ($type->exists ? [] : $fields as $field) {
            if (! array_key_exists($field, $type->getAttributes())) {
                $type->setAttribute($field, $field === 'access_restricted' ? false : null);
            }
        }
        if ($type->access_restricted) {
            $ids = array_values(array_unique(array_map('intval', array_filter((array) ($type->access_role_ids ?? []), fn ($id) => is_numeric($id)))));
            sort($ids);
            if ($ids === [] || Role::query()->whereIn('id', $ids)->count() !== count($ids)) {
                throw new \RuntimeException('Choose at least one role that may see documents of a restricted type.');
            }
            $type->access_role_ids = $ids;
        } else {
            $type->access_restricted = false;
            $type->access_role_ids = null;
        }

        if (blank($type->retention_basis)) {
            $type->retention_basis = $type->retention_months = $type->retention_action = null;

            return;
        }
        $months = (int) $type->retention_months;
        if (! array_key_exists((string) $type->retention_basis, self::RETENTION_BASES) || ! array_key_exists((string) $type->retention_action, self::RETENTION_ACTIONS)
            || $months < 1 || $months > self::RETENTION_MAX_MONTHS) {
            throw new \RuntimeException('A retention rule needs what it counts from, 1 to '.self::RETENTION_MAX_MONTHS.' months and what to do.');
        }
        // A replaced version is archived the moment the newer one is filed: after a newer version, only its file is left to delete.
        if ($type->retention_basis === 'superseded' && $type->retention_action !== 'delete_file') {
            throw new \RuntimeException('After a newer version, the older version is already archived: choose to delete its file.');
        }
        $type->retention_months = $months;
    }
}
