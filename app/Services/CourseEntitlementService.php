<?php

namespace App\Services;

use App\Models\Course;
use App\Models\Package;
use App\Models\User;
use App\Support\Audit\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class CourseEntitlementService
{
    public function grant(User $actor, Package $package, Course $course): bool
    {
        Gate::forUser($actor)->authorize('manageEntitlements', $course);

        return DB::transaction(function () use ($actor, $package, $course): bool {
            $inserted = DB::table('package_course')->insertOrIgnore([
                'package_id' => $package->id,
                'course_id' => $course->id,
                'created_by' => $actor->id,
                'created_at' => now(),
            ]) === 1;

            if ($inserted) {
                Audit::logAs($actor, 'course.entitlement_created', $course, [
                    'package_id' => $package->id,
                    'course_id' => $course->id,
                ]);
            }

            return $inserted;
        });
    }

    public function revoke(User $actor, Package $package, Course $course): bool
    {
        Gate::forUser($actor)->authorize('manageEntitlements', $course);

        return DB::transaction(function () use ($actor, $package, $course): bool {
            $deleted = DB::table('package_course')
                ->where('package_id', $package->id)
                ->where('course_id', $course->id)
                ->delete() === 1;

            if ($deleted) {
                Audit::logAs($actor, 'course.entitlement_removed', $course, [
                    'package_id' => $package->id,
                    'course_id' => $course->id,
                ]);
            }

            return $deleted;
        });
    }
}
