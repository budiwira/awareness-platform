<?php

namespace App\Services;

use App\Enums\CourseAssignmentStatus;
use App\Models\CourseAssignment;

class CourseAssignmentLifecycleService
{
    public function start(CourseAssignment $assignment): void
    {
        if ($assignment->status !== CourseAssignmentStatus::Assigned) {
            return;
        }

        $assignment->forceFill([
            'status' => CourseAssignmentStatus::InProgress,
            'started_at' => now(),
        ])->save();
    }
}
