<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Package;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CourseEntitlementService
{
    public function grant(User $actor, Package $package, Course $course): bool
    {
        Gate::forUser($actor)->authorize('manageEntitlements', $course);

        return DB::transaction(function () use ($actor, $package, $course): bool {
            app(CourseLifecycleLock::class)->lock((int) $course->id);

            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            if ($lockedCourse->retired_at !== null) {
                throw ValidationException::withMessages([
                    'course_id' => 'Course sudah ditutup dan tidak dapat ditambahkan ke Package.',
                ]);
            }

            $alreadyGranted = DB::table('package_course')
                ->where('package_id', $package->id)
                ->where('course_id', $lockedCourse->id)
                ->exists();

            if ($alreadyGranted) {
                return false;
            }

            if (! $lockedCourse->versions()->where('state', 'published')->exists()) {
                throw ValidationException::withMessages([
                    'course' => 'Course harus memiliki versi terbit sebelum ditambahkan ke Package.',
                ]);
            }

            $inserted = DB::table('package_course')->insertOrIgnore([
                'package_id' => $package->id,
                'course_id' => $lockedCourse->id,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]) === 1;

            if ($inserted) {
                Audit::logAs($actor, 'course.entitlement_created', $lockedCourse, [
                    'package_id' => $package->id,
                    'course_id' => $lockedCourse->id,
                ]);
            }

            return $inserted;
        });
    }

    public function revoke(User $actor, Package $package, Course $course): bool
    {
        Gate::forUser($actor)->authorize('manageEntitlements', $course);

        return DB::transaction(function () use ($actor, $package, $course): bool {
            app(CourseLifecycleLock::class)->lock((int) $course->id);
            $lockedCourse = Course::query()->lockForUpdate()->findOrFail($course->id);
            $deleted = DB::table('package_course')
                ->where('package_id', $package->id)
                ->where('course_id', $lockedCourse->id)
                ->delete() === 1;

            if ($deleted) {
                Audit::logAs($actor, 'course.entitlement_removed', $lockedCourse, [
                    'package_id' => $package->id,
                    'course_id' => $lockedCourse->id,
                ]);
            }

            return $deleted;
        });
    }
}
