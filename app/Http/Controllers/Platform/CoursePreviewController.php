<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Services\CoursePreviewRuntimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CoursePreviewController extends Controller
{
    public function __construct(private readonly CoursePreviewRuntimeService $runtime) {}

    public function show(Request $request, Course $course, int $version): Response
    {
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return Inertia::render('Platform/Courses/Preview', $this->runtime->fresh($request->user(), $course, $courseVersion));
    }

    public function view(Request $request, Course $course, int $version): JsonResponse
    {
        $validated = $request->validate([
            'preview_state' => $this->stateRules(),
            'item_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->view($request->user(), $course, $courseVersion, $validated['preview_state'], $validated['item_id'] ?? null));
    }

    public function reset(Request $request, Course $course, int $version): JsonResponse
    {
        $validated = $request->validate(['preview_state' => $this->stateRules()]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);
        $this->runtime->view($request->user(), $course, $courseVersion, $validated['preview_state'], null);

        return response()->json($this->runtime->fresh($request->user(), $course, $courseVersion));
    }

    public function completeArticle(Request $request, Course $course, int $version, int $item): JsonResponse
    {
        $validated = $request->validate([
            'preview_state' => $this->stateRules(),
            'completed' => ['prohibited'],
            'completed_at' => ['prohibited'],
            'completion_method' => ['prohibited'],
        ]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->completeArticle($request->user(), $course, $courseVersion, $validated['preview_state'], $item));
    }

    public function startVideo(Request $request, Course $course, int $version, int $item): JsonResponse
    {
        $validated = $request->validate([
            'preview_state' => $this->stateRules(),
            'complete' => ['prohibited'],
            'percent' => ['prohibited'],
            'watched' => ['prohibited'],
        ]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->startVideo($request->user(), $course, $courseVersion, $validated['preview_state'], $item), 201);
    }

    public function recordVideo(Request $request, Course $course, int $version, int $item): JsonResponse
    {
        $validated = $request->validate([
            'preview_state' => $this->stateRules(),
            'session_id' => ['required', 'uuid'],
            'sequence' => ['required', 'integer', 'min:1'],
            'from_seconds' => ['required', 'numeric', 'min:0'],
            'to_seconds' => ['required', 'numeric', 'min:0'],
            'client_elapsed_ms' => ['required', 'integer', 'min:0', 'max:86400000'],
            'player_state' => ['required', Rule::in(['playing', 'paused', 'seeking', 'ended', 'hidden'])],
            'covered_duration_ms' => ['prohibited'],
            'coverage_percent' => ['prohibited'],
            'complete' => ['prohibited'],
            'completed' => ['prohibited'],
            'completed_at' => ['prohibited'],
            'percent' => ['prohibited'],
            'watched' => ['prohibited'],
            'watched_ranges' => ['prohibited'],
        ]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->recordVideo(
            $request->user(),
            $course,
            $courseVersion,
            $validated['preview_state'],
            $item,
            [
                'session_id' => $validated['session_id'],
                'sequence' => $validated['sequence'],
                'from_seconds' => $validated['from_seconds'],
                'to_seconds' => $validated['to_seconds'],
                'client_elapsed_ms' => $validated['client_elapsed_ms'],
                'player_state' => $validated['player_state'],
            ],
        ));
    }

    public function startQuiz(Request $request, Course $course, int $version, int $item): JsonResponse
    {
        $validated = $request->validate([
            'preview_state' => $this->stateRules(),
            'attempt_number' => ['prohibited'],
            'score' => ['prohibited'],
            'passed' => ['prohibited'],
        ]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->startQuiz($request->user(), $course, $courseVersion, $validated['preview_state'], $item), 201);
    }

    public function submitQuiz(Request $request, Course $course, int $version, int $item): JsonResponse
    {
        $validated = $request->validate([
            'preview_state' => $this->stateRules(),
            'answers' => ['required', 'array'],
            'answers.*' => ['nullable', 'integer', 'min:0'],
            'attempt_number' => ['prohibited'],
            'remaining_attempts' => ['prohibited'],
            'attempt_limit' => ['prohibited'],
            'score' => ['prohibited'],
            'passed' => ['prohibited'],
            'correct' => ['prohibited'],
            'original_correct_index' => ['prohibited'],
        ]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->submitQuiz($request->user(), $course, $courseVersion, $validated['preview_state'], $item, $validated['answers']));
    }

    public function reviewQuiz(Request $request, Course $course, int $version, int $item): JsonResponse
    {
        $validated = $request->validate(['preview_state' => $this->stateRules()]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->quizReview($request->user(), $course, $courseVersion, $validated['preview_state'], $item));
    }

    public function submitCaseStudy(Request $request, Course $course, int $version, int $item): JsonResponse
    {
        $validated = $request->validate([
            'preview_state' => $this->stateRules(),
            'decisions' => ['required', 'array', 'min:1'],
            'decisions.*' => ['required', 'array:scene_id,selected_option_id'],
            'decisions.*.scene_id' => ['required', 'integer', 'min:1'],
            'decisions.*.selected_option_id' => ['required', 'integer', 'min:1'],
            'score' => ['prohibited'],
            'quality' => ['prohibited'],
            'feedback' => ['prohibited'],
            'best' => ['prohibited'],
            'completed' => ['prohibited'],
        ]);
        $courseVersion = $this->runtime->version($request->user(), $course, $version);

        return response()->json($this->runtime->submitCaseStudy($request->user(), $course, $courseVersion, $validated['preview_state'], $item, $validated['decisions']));
    }

    /** @return array<int, mixed> */
    private function stateRules(): array
    {
        return ['required', 'string', 'max:'.(int) config('course_preview.max_token_bytes')];
    }
}
