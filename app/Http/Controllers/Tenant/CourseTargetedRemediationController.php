<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\CourseAssignment;
use App\Models\CourseTargetedRemediation;
use App\Services\CourseTargetedRemediationReadModel;
use App\Services\CourseTargetedRemediationService;
use App\Services\ExpiredTrialAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CourseTargetedRemediationController extends Controller
{
    public function __construct(
        private readonly CourseTargetedRemediationService $service,
        private readonly CourseTargetedRemediationReadModel $readModel,
    ) {}

    public function review(Request $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        $validated = $request->validate(['target_course_id' => ['required', 'integer']]);

        return response()->json($this->service->review($request->user(), $courseAssignment, $item, (int) $validated['target_course_id']));
    }

    public function store(Request $request, CourseAssignment $courseAssignment, int $item): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $validated = $request->validate([
            'target_course_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);
        $remediation = $this->service->assign(
            $request->user(), $courseAssignment, $item,
            (int) $validated['target_course_id'], $validated['reason'],
        );

        return redirect()->route('tenant.targeted-remediations.show', $remediation)
            ->with('success', 'Pembelajaran tambahan berhasil ditugaskan.');
    }

    public function show(Request $request, CourseTargetedRemediation $courseTargetedRemediation): Response
    {
        return Inertia::render('Tenant/TargetedRemediations/Show', [
            'remediation' => $this->readModel->tenantDetail($request->user(), $courseTargetedRemediation),
        ]);
    }

    public function cancel(Request $request, CourseTargetedRemediation $courseTargetedRemediation): RedirectResponse
    {
        app(ExpiredTrialAccess::class)->denyMutation($request);
        $validated = $request->validate(['cancellation_reason' => ['required', 'string', 'max:1000']]);
        $this->service->cancel($request->user(), $courseTargetedRemediation, $validated['cancellation_reason']);

        return back()->with('success', 'Pembelajaran tambahan dibatalkan tanpa mengubah penugasan Course.');
    }
}
