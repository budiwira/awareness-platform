<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CancelCourseAssignmentRequest;
use App\Http\Requests\Tenant\GrantCourseQuizAttemptRequest;
use App\Http\Requests\Tenant\StoreCourseAssignmentRequest;
use App\Models\CourseAssignment;
use App\Services\CourseAssignmentReadModel;
use App\Services\CourseAssignmentService;
use App\Services\CourseNeedsAttentionReadModel;
use App\Services\CourseQuizAttemptGrantService;
use App\Services\CourseTargetedRemediationReadModel;
use App\Services\ExpiredTrialAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CourseAssignmentController extends Controller
{
    public function __construct(
        private readonly CourseAssignmentService $assignments,
        private readonly CourseAssignmentReadModel $readModel,
        private readonly CourseQuizAttemptGrantService $quizGrants,
        private readonly CourseNeedsAttentionReadModel $needsAttention,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Tenant/CourseAssignments/Index', $this->readModel->index(
            $request->user(),
            $request->string('status')->toString(),
            $request->string('search')->toString(),
        ));
    }

    public function show(Request $request, CourseAssignment $courseAssignment): Response
    {
        return Inertia::render('Tenant/CourseAssignments/Show', [
            'assignment' => $this->readModel->detail($request->user(), $courseAssignment),
        ]);
    }

    public function certificate(Request $request, CourseAssignment $courseAssignment): Response
    {
        return Inertia::render('Courses/Certificate', [
            'certificate' => $this->readModel->certificate($request->user(), $courseAssignment),
            'back_url' => route('tenant.course-assignments.show', $courseAssignment),
        ]);
    }

    public function needsAttention(Request $request): Response
    {
        return Inertia::render('Tenant/CourseAssignments/NeedsAttention', [
            'assignments' => $this->needsAttention->list($request->user()),
            'target_courses' => app(CourseTargetedRemediationReadModel::class)->targetOptions($request->user()),
        ]);
    }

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

    public function grantQuizAttempt(GrantCourseQuizAttemptRequest $request, CourseAssignment $courseAssignment, int $item): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $this->quizGrants->grant($request->user(), $courseAssignment, $item, $request->string('reason')->toString());

        return back()->with('success', 'Satu attempt tambahan berhasil diberikan.');
    }
}
