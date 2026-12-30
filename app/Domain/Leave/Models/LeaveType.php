<?php

namespace App\Domain\Leave\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Organisation\Enums\ActiveStatus;
use App\Support\Money\IndianNumber;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** A kind of leave (§25). Entitlements live on the leave policy, not here. */
#[Fillable(['tenant_id', 'name', 'description', 'code', 'category', 'unit', 'min_request_units', 'max_request_units', 'is_paid', 'allow_half_day', 'is_encashable', 'requires_document', 'requires_approval', 'cancellation_policy', 'applicable_gender', 'colour', 'sort_order', 'status', 'effective_from', 'effective_to'])]
class LeaveType extends Model
{
    use Auditable, BelongsToTenant;

    protected $attributes = ['unit' => 'days', 'requires_approval' => true, 'requires_document' => false, 'cancellation_policy' => 'self'];

    protected function casts(): array
    {
        return [
            'is_paid' => 'boolean',
            'allow_half_day' => 'boolean',
            'is_encashable' => 'boolean',
            'requires_document' => 'boolean',
            'requires_approval' => 'boolean',
            'min_request_units' => 'float',
            'max_request_units' => 'float',
            'effective_from' => 'date',
            'effective_to' => 'date',
            'sort_order' => 'integer',
            'status' => ActiveStatus::class,
        ];
    }

    /** HCM programme: an hourly type is requested in hours on one day; its balance is held in hours. */
    public function isHourly(): bool
    {
        return $this->unit === 'hours';
    }

    /** Days (or any balance) as screens show them: "12", "1.25"; never rounded to one place. */
    public static function figure(float|string|null $days): string
    {
        return rtrim(rtrim(number_format((float) $days, 2, '.', ''), '0'), '.') ?: '0';
    }

    /** A quantity of hours as screens show it: "2.5 h". */
    public static function hoursLabel(float|string|null $hours): string
    {
        return (rtrim(rtrim(IndianNumber::format((float) $hours, 2), '0'), '.') ?: '0').' h';
    }

    public function auditModule(): string
    {
        return 'leave';
    }

    public function auditLabel(): string
    {
        return "{$this->name} ({$this->code})";
    }
}
