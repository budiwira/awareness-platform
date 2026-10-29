<?php

namespace App\Services;

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Models\Course;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PhishingCourseRemediationService
{
    public function assign(PhishingTarget $target): bool
    {
        try {
            return DB::transaction(function () use ($target): bool {
                $lockedTarget = PhishingTarget::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
                $campaign = PhishingCampaign::query()->whereKey($lockedTarget->campaign_id)->firstOrFail();
                if ($campaign->remediation_course_id === null) {
                    return false;
                }

                app(CourseLifecycleLock::class)->lock((int) $campaign->remediation_course_id);
                $course = Course::query()->whereKey($campaign->remediation_course_id)->whereNull('retired_at')->first();
                $version = $course?->currentPublishedVersion()->where('state', 'published')->first();
                if (! $course || ! $version) {
                    throw ValidationException::withMessages(['remediation_course_id' => 'Course remediasi tidak lagi dapat ditugaskan.']);
                }

                $resolution = app(CourseAssignmentService::class)->resolvePinned(
                    (string) $campaign->tenant_id,
                    (int) $lockedTarget->user_id,
                    (int) $course->id,
                    (int) $version->id,
                    (int) $campaign->created_by,
                    AwarenessProgramCompletionPolicy::RequireFreshCompletion,
                );
                if ($resolution['outcome'] === 'blocked' || ! $resolution['assignment']) {
                    throw ValidationException::withMessages(['remediation_course_id' => 'Learner tidak memenuhi syarat remediasi Course.']);
                }

                $actor = User::withTrashed()->find($campaign->created_by);
                Audit::logForTenant((string) $campaign->tenant_id, 'phishing.course_remediation_resolved', $resolution['assignment'], [
                    'campaign_id' => $campaign->id,
                    'phishing_target_id' => $lockedTarget->id,
                    'course_id' => $course->id,
                    'course_version_id' => $version->id,
                    'resolution' => $resolution['outcome'],
                ], $actor);

                return true;
            }, 3);
        } catch (ValidationException $exception) {
            Audit::logForTenant((string) $target->campaign->tenant_id, 'phishing.course_remediation_blocked', $target, [
                'campaign_id' => $target->campaign_id,
                'reason' => 'course_not_assignable',
            ]);

            return false;
        }
    }
}
