<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CancelCourseAssignmentRequest;
use App\Http\Requests\Tenant\StoreCourseAssignmentRequest;
use App\Models\CourseAssignment;
use App\Services\CourseAssignmentService;
use App\Services\ExpiredTrialAccess;
use Illuminate\Http\RedirectResponse;

class CourseAssignmentController extends Controller
{
    public function __construct(private readonly CourseAssignmentService $assignments) {}

    public function store(StoreCourseAssignmentRequest $request): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $this->assignments->create($request->user(), $request->integer('learner_id'), $request->integer('course_id'));

        return back()->with('success', 'Course berhasil ditugaskan.');
    }

    public function cancel(CancelCourseAssignmentRequest $request, CourseAssignment $courseAssignment): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $this->assignments->cancel($request->user(), $courseAssignment, $request->string('cancellation_reason')->toString());

        return back()->with('success', 'Penugasan Course dibatalkan.');
    }
}
