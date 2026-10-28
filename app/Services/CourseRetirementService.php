<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CourseRetirementService
{
    public function retire(User $actor, Course $course, string $reason): Course
    {
        abort_unless(
            $actor->is_active
                && $actor->deleted_at === null
                && $actor->role === UserRole::SuperAdmin,
            403,
            'Hanya Platform Admin aktif yang dapat menutup Course.',
        );

        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'Alasan penutupan Course wajib diisi.',
            ]);
        }

        if (mb_strlen($reason) > 1000) {
            throw ValidationException::withMessages([
                'reason' => 'Alasan penutupan Course maksimal 1000 karakter.',
            ]);
        }

        return DB::transaction(function () use ($actor, $course, $reason): Course {
            app(CourseLifecycleLock::class)->lock((int) $course->id);

            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);

            if ($lockedCourse->retired_at !== null) {
                throw ValidationException::withMessages([
                    'course_id' => 'Course sudah ditutup dan tidak dapat diubah kembali.',
                ]);
            }

            $lockedCourse->forceFill([
                'retired_at' => now(),
                'retired_by' => $actor->id,
                'retirement_reason' => $reason,
            ])->save();

            Audit::logAs($actor, 'course.retired', $lockedCourse, [
                'course_id' => $lockedCourse->id,
                'retired_at' => $lockedCourse->retired_at?->toIso8601String(),
                'retired_by' => $lockedCourse->retired_by,
                'retirement_reason' => $lockedCourse->retirement_reason,
            ]);

            return $lockedCourse->fresh();
        });
    }
}
