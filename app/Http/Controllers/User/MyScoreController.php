<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\ModuleAssignment;
use App\Models\QuizAttempt;
use App\Services\Reporting\LearningEvidenceReconciliation;
use App\Support\Scoring\AwarenessScoreProjection;
use Illuminate\Http\Request;
use Inertia\Inertia;

class MyScoreController extends Controller
{
    public function __construct(
        private AwarenessScoreProjection $awarenessScore,
        private LearningEvidenceReconciliation $learningEvidence,
    ) {}

    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $assignments = ModuleAssignment::with('module:id,title')
            ->where('user_id', $userId)->orderBy('created_at', 'desc')->get();

        $attempts = QuizAttempt::with('quiz:id,title')
            ->where('user_id', $userId)->whereNull('course_assignment_id')->orderBy('created_at', 'desc')->get();

        $score = $this->awarenessScore->forLearner($request->user());
        $learning = $this->learningEvidence->forLearner($request->user());

        $stats = [
            'assigned' => $assignments->count(),
            'completed' => $assignments->where('status', 'completed')->count(),
            'attempts' => $attempts->count(),
            'avg_score' => (int) round($attempts->avg('score') ?? 0),
        ];

        return Inertia::render('User/MyScore/Index', [
            'score' => $score,
            'stats' => $stats,
            'assignments' => $assignments,
            'attempts' => $attempts->map(fn (QuizAttempt $attempt) => [
                'id' => $attempt->id,
                'score' => $attempt->score,
                'passed' => $attempt->passed,
                'status' => $attempt->status,
                'submitted_at' => $attempt->submitted_at,
                'review_allowed' => $attempt->status === 'submitted' && $attempt->passed === true,
                'quiz' => $attempt->quiz ? [
                    'id' => $attempt->quiz->id,
                    'title' => $attempt->quiz->title,
                ] : null,
            ]),
            'learning' => $learning,
        ]);
    }
}
