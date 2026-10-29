<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\SubmitCourseQuizRequest;
use App\Models\CourseAssignment;
use App\Models\QuizAttempt;
use App\Services\CourseQuizRuntimeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CourseQuizController extends Controller
{
    public function __construct(private readonly CourseQuizRuntimeService $runtime) {}

    public function start(Request $request, CourseAssignment $courseAssignment, int $item): JsonResponse
    {
        $request->validate([
            'attempt_number' => ['prohibited'],
            'remaining_attempts' => ['prohibited'],
            'attempt_limit' => ['prohibited'],
            'score' => ['prohibited'],
            'passed' => ['prohibited'],
            'purpose' => ['prohibited'],
            'baseline' => ['prohibited'],
            'best_posttest_score' => ['prohibited'],
            'learning_gain' => ['prohibited'],
            'cooldown_until' => ['prohibited'],
        ]);

        return response()->json($this->runtime->start($request->user(), $courseAssignment, $item));
    }

    public function attempt(Request $request, CourseAssignment $courseAssignment, int $item, QuizAttempt $attempt): JsonResponse
    {
        return response()->json($this->runtime->attemptPayload($request->user(), $courseAssignment, $item, $attempt));
    }

    public function submit(SubmitCourseQuizRequest $request, CourseAssignment $courseAssignment, int $item, QuizAttempt $attempt): JsonResponse
    {
        return response()->json($this->runtime->submit(
            $request->user(),
            $courseAssignment,
            $item,
            $attempt,
            $request->validated('answers'),
        ));
    }

    public function review(Request $request, CourseAssignment $courseAssignment, int $item, QuizAttempt $attempt): JsonResponse
    {
        return response()->json($this->runtime->review($request->user(), $courseAssignment, $item, $attempt));
    }
}
