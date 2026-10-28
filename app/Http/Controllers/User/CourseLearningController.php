<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\StartCourseVideoSessionRequest;
use App\Http\Requests\User\StoreCourseVideoEventRequest;
use App\Models\CourseAssignment;
use App\Services\CourseCompletionService;
use App\Services\CourseLearnerReadModel;
use App\Services\CourseTargetedRemediationReadModel;
use App\Services\CourseVideoPlaybackService;
use App\Services\LearningPathAssignmentReadModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CourseLearningController extends Controller
{
    public function __construct(
        private readonly CourseLearnerReadModel $readModel,
        private readonly CourseCompletionService $completion,
        private readonly CourseVideoPlaybackService $videoPlayback,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('User/Courses/Index', $this->readModel->assignments($request->user()) + app(LearningPathAssignmentReadModel::class)->learnerIndex($request->user()) + app(CourseTargetedRemediationReadModel::class)->learnerIndex($request->user()) + [
            'error' => null,
        ]);
    }

    public function show(Request $request, CourseAssignment $courseAssignment): Response
    {
        return Inertia::render('User/Courses/Show', [
            'runtime' => $this->readModel->course($request->user(), $courseAssignment),
        ]);
    }

    public function item(Request $request, CourseAssignment $courseAssignment, int $item): Response
    {
        return Inertia::render('User/Courses/Show', [
            'runtime' => $this->readModel->course($request->user(), $courseAssignment, $item),
        ]);
    }

    public function continue(Request $request, CourseAssignment $courseAssignment): RedirectResponse
    {
        $runtime = $this->readModel->course($request->user(), $courseAssignment);
        if ($runtime['continue_learning'] === null) {
            return redirect()->route('user.courses.show', $courseAssignment);
        }

        return redirect()->route('user.courses.items.show', [$courseAssignment, $runtime['continue_learning']['item_id']]);
    }

    public function certificate(Request $request, CourseAssignment $courseAssignment): Response
    {
        return Inertia::render('Courses/Certificate', [
            'certificate' => $this->readModel->certificate($request->user(), $courseAssignment),
            'back_url' => route('user.certificates.index'),
        ]);
    }

    public function completeArticle(Request $request, CourseAssignment $courseAssignment, int $item): RedirectResponse
    {
        $request->validate([
            'completion_method' => ['prohibited'],
            'completed_at' => ['prohibited'],
            'tenant_id' => ['prohibited'],
            'learning_item_id' => ['prohibited'],
        ]);
        $this->completion->completeArticle($request->user(), $courseAssignment, $item);

        return redirect()->route('user.courses.show', $courseAssignment)->with('success', 'Article ditandai selesai.');
    }

    public function startVideoSession(StartCourseVideoSessionRequest $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        $session = $this->videoPlayback->createSession($request->user(), $courseAssignment, $item);

        return response()->json([
            'session_id' => $session->id,
            'expires_at' => $session->expires_at->toIso8601String(),
            'heartbeat_seconds' => (int) config('course_video.heartbeat_seconds'),
        ], 201);
    }

    public function storeVideoEvent(StoreCourseVideoEventRequest $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        $validated = $request->validated();
        $result = $this->videoPlayback->recordEvent(
            $request->user(),
            $courseAssignment,
            $item,
            $validated['session_id'],
            [
                'sequence' => $validated['sequence'],
                'from_seconds' => $validated['from_seconds'],
                'to_seconds' => $validated['to_seconds'],
                'client_elapsed_ms' => $validated['client_elapsed_ms'],
                'player_state' => $validated['player_state'],
            ],
        );

        return response()->json($result);
    }

    public function completeVideoForE2e(Request $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        abort_unless(app()->environment('e2e') && config('database.connections.'.config('database.default').'.database') === 'awareness_e2e', 404);
        $session = $this->videoPlayback->createSession($request->user(), $courseAssignment, $item);
        $this->videoPlayback->recordEvent($request->user(), $courseAssignment, $item, $session->id, [
            'sequence' => 1, 'from_seconds' => 0, 'to_seconds' => 0, 'client_elapsed_ms' => 0, 'player_state' => 'playing',
        ]);
        $session->fresh()->forceFill(['last_server_received_at' => now()->subSeconds(10)])->save();
        $result = $this->videoPlayback->recordEvent($request->user(), $courseAssignment, $item, $session->id, [
            'sequence' => 2, 'from_seconds' => 0, 'to_seconds' => 9, 'client_elapsed_ms' => 9000, 'player_state' => 'ended',
        ]);

        return response()->json($result);
    }
}
