<?php

namespace App\Domain\Attendance\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Platform\Services\SettingsRepository;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['tenant_id', 'holiday_calendar_id', 'holiday_library_entry_id', 'date', 'name', 'type', 'is_half_day', 'half_day_session'])]
class Holiday extends Model
{
    use Auditable, BelongsToTenant;

    protected function casts(): array
    {
        return ['date' => 'date', 'is_half_day' => 'boolean'];
    }

    public function auditModule(): string
    {
        return 'attendance';
    }

    public function auditLabel(): string
    {
        return $this->name.' ('.$this->date?->toDateString().')';
    }

    public const SESSIONS = ['first_half' => 'First half', 'second_half' => 'Second half'];

    /**
     * HCM programme M5: the half that is off on a half-day holiday (null on a full holiday). The other half is a working
     * half. Half-day holidays count as half days only while `attendance.half_day_holidays` is on.
     */
    public function offSession(): ?string
    {
        if (! $this->is_half_day || ! app(SettingsRepository::class)->get('attendance.half_day_holidays', true)) {
            return null;
        }

        return $this->half_day_session === 'first_half' ? 'first_half' : 'second_half';
    }

    /** The working half of a half-day holiday (null on a full holiday). */
    public function workingSession(): ?string
    {
        return match ($this->offSession()) {
            'first_half' => 'second_half',
            'second_half' => 'first_half',
            default => null,
        };
    }

    public function calendar(): BelongsTo
    {
        return $this->belongsTo(HolidayCalendar::class, 'holiday_calendar_id');
    }

    /** The platform holiday library entry this holiday was copied from (null when entered by hand). */
    public function libraryEntry(): BelongsTo
    {
        return $this->belongsTo(HolidayLibraryEntry::class, 'holiday_library_entry_id');
    }
}
