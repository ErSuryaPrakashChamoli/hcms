<?php

namespace App\Domain\Integration\Services;

use App\Domain\Integration\Exceptions\IntegrationRejected;
use App\Domain\Integration\Models\IntegrationMapping;
use App\Domain\Integration\Models\IntegrationSystem;
use App\Domain\Integration\Support\LinkableEntities;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Phase 14 (ADR-0014 addendum): an external value for a dimension (company, department, grade, …)
 * → the HumIQ record. Without an explicit mapping the HumIQ code is the default mapping. Enum
 * or label equality is never assumed.
 */
final class IntegrationMappings
{
    public function __construct(private readonly LinkableEntities $entities) {}

    public function map(IntegrationSystem $system, string $dimension, string $externalValue, Model $target): IntegrationMapping
    {
        $alias = $this->entities->aliasFor($target);
        if ($alias !== $dimension) {
            throw new IntegrationRejected("A {$dimension} value must map to a {$dimension}.");
        }
        $externalValue = trim($externalValue);
        if ($externalValue === '' || mb_strlen($externalValue) > 191) {
            throw new IntegrationRejected('An external value is needed (at most 191 characters).');
        }

        try {
            return IntegrationMapping::query()->create(['integration_system_id' => $system->id, 'dimension' => $dimension, 'external_value' => $externalValue, 'humiq_type' => $alias, 'humiq_id' => $target->getKey()]);
        } catch (UniqueConstraintViolationException) {
            throw new IntegrationRejected('That external value is already mapped.', 'duplicate', 409);
        }
    }

    /**
     * RMS integration: the record an explicit, active mapping names for this value — never a fallback on codes or numeric
     * ids (names coming from a recruitment system are resolved by MasterResolver instead). Compared without case.
     */
    public function mapped(IntegrationSystem $system, string $dimension, string $externalValue): ?Model
    {
        $value = trim($externalValue);
        if ($value === '') {
            return null;
        }
        $mapping = IntegrationMapping::query()->where('integration_system_id', $system->id)->where('dimension', $dimension)->where('status', 'active')
            ->where(fn ($q) => $q->where('external_value', $value)->orWhereRaw('LOWER(external_value) = ?', [mb_strtolower($value)]))->orderBy('id')->first();

        return $mapping !== null ? $this->entities->find($mapping->humiq_type, (int) $mapping->humiq_id) : null;
    }

    /**
     * RMS integration: maps the value, or points an existing mapping of the same value at another record (audited by the
     * model). Used by the needs-review answers, so a value is asked once.
     */
    public function remember(IntegrationSystem $system, string $dimension, string $externalValue, Model $target): IntegrationMapping
    {
        $alias = $this->entities->aliasFor($target);
        if ($alias !== $dimension) {
            throw new IntegrationRejected("A {$dimension} value must map to a {$dimension}.");
        }
        $value = trim($externalValue);
        $existing = IntegrationMapping::query()->where('integration_system_id', $system->id)->where('dimension', $dimension)
            ->where(fn ($q) => $q->where('external_value', $value)->orWhereRaw('LOWER(external_value) = ?', [mb_strtolower($value)]))->orderBy('id')->first();
        if ($existing === null) {
            return $this->map($system, $dimension, $value, $target);
        }
        $existing->update(['humiq_type' => $alias, 'humiq_id' => $target->getKey(), 'status' => 'active']);

        return $existing;
    }

    public function resolve(IntegrationSystem $system, string $dimension, string $externalValue): ?Model
    {
        $this->entities->classFor($dimension);
        $mapping = IntegrationMapping::query()->where('integration_system_id', $system->id)->where('dimension', $dimension)->where('external_value', trim($externalValue))->where('status', 'active')->first();

        return $mapping !== null ? $this->entities->find($mapping->humiq_type, $mapping->humiq_id) : $this->entities->findByCodeOrId($dimension, trim($externalValue));
    }
}
