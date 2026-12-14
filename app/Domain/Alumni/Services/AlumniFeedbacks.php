<?php

namespace App\Domain\Alumni\Services;

use App\Domain\Alumni\Models\AlumniFeedback;
use App\Domain\Alumni\Models\AlumniProfile;
use App\Domain\Feedback\Models\FeedbackTemplate;
use App\Domain\Feedback\Support\FeedbackQuestions;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Scopes\AccessScope;
use App\Domain\Platform\Services\SettingsRepository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Alumni feedback (§62): a former employee rates the company (1–5), may add a comment, and answers the questions of the
 * active alumni feedback template (Forms & templates → Feedback templates, process "alumni"; the newest if several).
 * Open while `alumni.feedback.enabled` is on (off by default); once given, again only after `alumni.feedback.every_days`
 * (0 = once). Only the alumnus gives it, from the alumni portal, for their own profile.
 */
final class AlumniFeedbacks
{
    public const PROCESS = 'alumni';

    public const COMMENT_MAX = 2000;

    public function __construct(private readonly SettingsRepository $settings) {}

    public function enabled(): bool
    {
        return (bool) $this->settings->get('alumni.feedback.enabled', false);
    }

    public function everyDays(): int
    {
        return max(0, (int) $this->settings->get('alumni.feedback.every_days', 365));
    }

    public function template(): ?FeedbackTemplate
    {
        return FeedbackTemplate::query()->active()->where('process', self::PROCESS)->latest('id')->first();
    }

    /** The date the alumnus may give feedback again (null: now, or never when feedback is once only and given). */
    public function nextOn(AlumniProfile $profile): ?Carbon
    {
        $last = AlumniFeedback::query()->withoutGlobalScope(AccessScope::class)->where('alumni_profile_id', $profile->id)->latest('created_at')->value('created_at');
        if ($last === null) {
            return null;
        }
        $days = $this->everyDays();

        return $days === 0 ? null : Carbon::parse($last)->startOfDay()->addDays($days);
    }

    public function given(AlumniProfile $profile): bool
    {
        return AlumniFeedback::query()->withoutGlobalScope(AccessScope::class)->where('alumni_profile_id', $profile->id)->exists();
    }

    public function mayGive(AlumniProfile $profile): bool
    {
        if (! $this->enabled() || ! $profile->portal_enabled) {
            return false;
        }
        if (! $this->given($profile)) {
            return true;
        }
        $next = $this->nextOn($profile);

        return $next !== null && ! $next->isFuture();
    }

    /**
     * @param  array<string, mixed>  $answers  question key => answer, for the template's questions
     */
    public function give(AlumniProfile $profile, mixed $rating, ?string $comments, array $answers, User $actor): AlumniFeedback
    {
        if (! $this->enabled()) {
            throw new RuntimeException('Alumni feedback is not open.');
        }
        if (! $profile->portal_enabled || ! $actor->hasPermission('alumni.portal') || (int) $profile->employee()->withoutGlobalScope(AccessScope::class)->value('user_id') !== (int) $actor->id) {
            throw new RuntimeException('You can give feedback only on your own alumni profile.');
        }
        if (! is_numeric($rating) || (int) $rating != $rating || (int) $rating < 1 || (int) $rating > 5) {
            throw new RuntimeException('Rate from 1 to 5.');
        }
        $comments = trim((string) $comments);
        if (mb_strlen($comments) > self::COMMENT_MAX) {
            throw new RuntimeException('The comment is longer than '.self::COMMENT_MAX.' characters.');
        }
        $template = $this->template();
        $questions = $template ? (array) $template->questions : [];
        $clean = $questions === [] ? [] : FeedbackQuestions::validate($questions, $answers);

        return DB::transaction(function () use ($profile, $rating, $comments, $template, $questions, $clean) {
            AlumniProfile::query()->withoutGlobalScope(AccessScope::class)->whereKey($profile->id)->lockForUpdate()->firstOrFail();
            if ($this->given($profile)) {
                $next = $this->nextOn($profile);
                if ($next === null) {
                    throw new RuntimeException('You have already given your feedback.');
                }
                if ($next->isFuture()) {
                    throw new RuntimeException('You can give feedback again from '.$next->format('d M Y').'.');
                }
            }

            $feedback = new AlumniFeedback([
                'alumni_profile_id' => $profile->id,
                'employee_id' => $profile->employee_id,
                'feedback_template_id' => $template?->id,
                'rating' => (int) $rating,
                'comments' => $comments === '' ? null : $comments,
                'questions' => $questions === [] ? null : $questions,
                'answers' => $clean === [] ? null : $clean,
            ]);
            $feedback->withAuditReason('Alumni feedback given')->save();

            return $feedback;
        });
    }
}
