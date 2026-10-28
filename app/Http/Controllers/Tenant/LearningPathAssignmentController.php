<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\AwarenessProgramCompletionPolicy;
use App\Http\Controllers\Controller;
use App\Models\LearningPathAssignment;
use App\Services\LearningPathAssignmentReadModel;
use App\Services\LearningPathAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class LearningPathAssignmentController extends Controller
{
    public function __construct(private readonly LearningPathAssignmentService $service, private readonly LearningPathAssignmentReadModel $readModel) {}

    public function index(Request $request): Response
    {
        return Inertia::render('Tenant/LearningPathAssignments/Index', $this->readModel->tenantIndex($request->user()));
    }

    public function review(Request $request): JsonResponse
    {
        $validated = $request->validate($this->assignmentRules());

        return response()->json($this->service->review($request->user(), (int) $validated['learner_id'], (int) $validated['learning_path_id'], AwarenessProgramCompletionPolicy::from($validated['completion_policy'])));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate($this->assignmentRules());
        $assignment = $this->service->assign($request->user(), (int) $validated['learner_id'], (int) $validated['learning_path_id'], AwarenessProgramCompletionPolicy::from($validated['completion_policy']));

        return redirect()->route('tenant.learning-path-assignments.show', $assignment)->with('success', 'Learning Path berhasil ditugaskan dengan snapshot Course yang tetap.');
    }

    public function show(Request $request, LearningPathAssignment $learningPathAssignment): Response
    {
        return Inertia::render('Tenant/LearningPathAssignments/Show', ['assignment' => $this->readModel->tenantDetail($request->user(), $learningPathAssignment)]);
    }

    public function cancel(Request $request, LearningPathAssignment $learningPathAssignment): RedirectResponse
    {
        $validated = $request->validate(['cancellation_reason' => ['required', 'string', 'max:1000']]);
        $this->service->cancel($request->user(), $learningPathAssignment, $validated['cancellation_reason']);

        return back()->with('success', 'Learning Path dibatalkan. CourseAssignment dan bukti belajar tetap tersimpan.');
    }

    /** @return array<string, mixed> */
    private function assignmentRules(): array
    {
        return ['learner_id' => ['required', 'integer'], 'learning_path_id' => ['required', 'integer'], 'completion_policy' => ['required', Rule::enum(AwarenessProgramCompletionPolicy::class)]];
    }
}
