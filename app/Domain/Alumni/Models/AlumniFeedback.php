<?php

namespace App\Domain\Alumni\Models;

use App\Domain\Audit\Concerns\Auditable;
use App\Domain\Employment\Models\Employee;
use App\Domain\Feedback\Models\FeedbackTemplate;
use App\Domain\Identity\Concerns\ScopedByEmployee;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One alumni feedback (AlumniFeedbackService): an overall rating, an optional comment and the answers to the alumni
 * feedback template's questions (copied onto the row). The audit trail records that feedback was given and the rating
 * (masked), never the comment or the answers; HR reads only grouped results (AlumniFeedbackResults).
 */
#[Fillable(['tenant_id', 'alumni_profile_id', 'employee_id', 'feedback_template_id', 'rating', 'comments', 'questions', 'answers'])]
class AlumniFeedback extends Model
{
    use Auditable, BelongsToTenant;
    use ScopedByEmployee;

    protected $table = 'alumni_feedback';

    protected function casts(): array
    {
        return ['rating' => 'integer', 'questions' => 'array', 'answers' => 'array'];
    }

    public function auditModule(): string
    {
        return 'alumni';
    }

    public function auditLabel(): string
    {
        return 'Alumni feedback';
    }

    public function auditSensitiveAttributes(): array
    {
        return ['rating'];
    }

    public function auditExcludedAttributes(): array
    {
        return [...config('humiq.audit.ignored_attributes', []), 'comments', 'questions', 'answers'];
    }

    public function profile(): BelongsTo
    {
        return $this->belongsTo(AlumniProfile::class, 'alumni_profile_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(FeedbackTemplate::class, 'feedback_template_id');
    }
}
