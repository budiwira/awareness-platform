<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Quiz;
use App\Models\TrainingModule;
use App\Services\LegacyModuleAuthoringGuard;
use App\Support\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class QuizController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', Quiz::class);

        $quizzes = Quiz::whereNotNull('training_module_id')
            ->with([
                'module' => fn ($query) => $query->select(['id', 'title'])->withExists('assignments'),
                'questions',
            ])
            ->orderBy('created_at', 'desc')
            ->get();

        $modules = TrainingModule::doesntHave('assignments')->orderBy('title')->get(['id', 'title']);

        return Inertia::render('Platform/Quizzes/Index', [
            'quizzes' => $quizzes,
            'modules' => $modules,
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', Quiz::class);

        $validated = $request->validate([
            'training_module_id' => ['required', 'exists:training_modules,id'],
            'purpose' => ['required', 'in:pretest,posttest,practice'],
            'title' => ['required', 'string', 'max:255'],
            'passing_score' => ['required', 'integer', 'min:1', 'max:100'],
        ]);

        $module = TrainingModule::query()->findOrFail($validated['training_module_id']);
        app(LegacyModuleAuthoringGuard::class)->assertMutable($module);

        $quiz = Quiz::create($validated);
        Audit::log('quiz.created', $quiz, ['title' => $quiz->title]);

        return redirect()->route('platform.quizzes.show', $quiz);
    }

    public function show(Quiz $quiz)
    {
        Gate::authorize('viewAny', Quiz::class);
        abort_if($quiz->course_version_id !== null, 404);

        $quiz->load(['module:id,title', 'questions']);

        return Inertia::render('Platform/Quizzes/Show', [
            'quiz' => $quiz,
            'isFrozen' => $quiz->module?->assignments()->exists() ?? true,
        ]);
    }

    public function storeQuestion(Request $request, Quiz $quiz)
    {
        Gate::authorize('create', Quiz::class);
        abort_if($quiz->course_version_id !== null, 404);
        $module = TrainingModule::query()->findOrFail($quiz->training_module_id);
        app(LegacyModuleAuthoringGuard::class)->assertMutable($module);

        $validated = $request->validate([
            'question' => ['required', 'string', 'max:1000'],
            'options' => ['required', 'array', 'min:2', 'max:6'],
            'options.*' => ['required', 'string', 'max:255'],
            'correct_index' => ['required', 'integer', 'min:0'],
        ]);

        // Kunci jawaban harus menunjuk pilihan yang benar-benar ada
        if ($validated['correct_index'] >= count($validated['options'])) {
            return redirect()->back()->withErrors(['correct_index' => 'Kunci jawaban melebihi jumlah pilihan.']);
        }

        $quiz->questions()->create($validated);
        Audit::log('quiz.question_added', $quiz);

        return redirect()->route('platform.quizzes.show', $quiz);
    }
}
