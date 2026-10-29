<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\TrainingModule;
use App\Services\AssessmentLifecycle;
use App\Services\LegacyModuleAuthoringGuard;
use App\Support\Audit\Audit;
use App\Support\RichContentSanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class TrainingModuleController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', TrainingModule::class);

        $modules = TrainingModule::withCount('assignments')
            ->with('quiz')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($module) {
                return [
                    'id' => $module->id,
                    'title' => $module->title,
                    'description' => $module->description,
                    'duration_minutes' => $module->duration_minutes,
                    'status' => $module->status,
                    'is_active' => $module->is_active,
                    'assignments_count' => $module->assignments_count,
                    'has_quiz' => $module->quiz !== null,
                    'created_at' => $module->created_at,
                ];
            });

        return Inertia::render('Platform/TrainingModules/Index', ['modules' => $modules]);
    }

    public function show(TrainingModule $module)
    {
        Gate::authorize('viewAny', TrainingModule::class);

        $module->load(['quiz.questions', 'assignments']);

        $stats = [
            'assignments_count' => $module->assignments()->count(),
            'completed_count' => $module->assignments()->where('status', 'completed')->count(),
            'avg_score' => round(QuizAttempt::whereHas('quiz', fn ($q) => $q->where('training_module_id', $module->id))->where('status', 'submitted')->avg('score') ?? 0),
        ];

        return Inertia::render('Platform/TrainingModules/Show', [
            'module' => $module,
            'stats' => $stats,
        ]);
    }

    public function create()
    {
        Gate::authorize('create', TrainingModule::class);

        return Inertia::render('Platform/TrainingModules/Wizard', [
            'module' => null,
            'quizzes' => collect(),
        ]);
    }

    public function edit(TrainingModule $module)
    {
        Gate::authorize('update', $module);

        $module->load('quiz');

        return Inertia::render('Platform/TrainingModules/Wizard', [
            'module' => $module,
            'quizzes' => Quiz::where('training_module_id', $module->id)->orderBy('title')->get(['id', 'title', 'passing_score', 'purpose']),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', TrainingModule::class);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'content_html' => ['required', 'string', 'max:65535'],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'in:draft,published'],
            'passing_score' => ['nullable', 'integer', 'min:0', 'max:100'],
            'pretest_quiz_id' => ['prohibited'],
            'posttest_quiz_id' => ['prohibited'],
        ]);

        $cleanHtml = RichContentSanitizer::clean($validated['content_html']);

        $module = TrainingModule::create([
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'content_html' => $cleanHtml,
            'content' => trim(strip_tags($cleanHtml)),
            'duration_minutes' => $validated['duration_minutes'],
            'status' => $validated['status'],
        ]);

        Audit::log('module.created', $module, ['title' => $module->title, 'status' => $module->status]);

        return redirect()->route('platform.modules.show', $module)->with('success', 'Modul berhasil dibuat.');
    }

    public function update(Request $request, TrainingModule $module)
    {
        Gate::authorize('update', $module);
        app(LegacyModuleAuthoringGuard::class)->assertMutable($module);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'content_html' => ['required', 'string', 'max:65535'],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'status' => ['required', 'in:draft,published,archived'],
            'is_active' => ['required', 'boolean'],
            'pretest_quiz_id' => ['nullable', 'integer', Rule::exists('quizzes', 'id')->where('training_module_id', $module->id)->where('purpose', 'pretest')],
            'posttest_quiz_id' => ['nullable', 'integer', Rule::exists('quizzes', 'id')->where('training_module_id', $module->id)->where('purpose', 'posttest')],
        ]);

        $cleanHtml = RichContentSanitizer::clean($validated['content_html']);
        $validated['content_html'] = $cleanHtml;
        $validated['content'] = trim(strip_tags($cleanHtml));

        if ($validated['status'] === 'published') {
            $module->fill([
                'pretest_quiz_id' => $validated['pretest_quiz_id'] ?? $module->pretest_quiz_id,
                'posttest_quiz_id' => $validated['posttest_quiz_id'] ?? $module->posttest_quiz_id,
            ]);
            $module->unsetRelation('pretestQuiz');
            $module->unsetRelation('posttestQuiz');
            $this->assertPublishable($module);
        }

        $module->update($validated);
        Audit::log('module.updated', $module, ['title' => $module->title, 'status' => $module->status]);

        return redirect()->route('platform.modules.show', $module)->with('success', 'Modul berhasil diperbarui.');
    }

    public function publish(TrainingModule $module)
    {
        Gate::authorize('update', $module);
        app(LegacyModuleAuthoringGuard::class)->assertMutable($module);

        $this->assertPublishable($module);

        $module->update(['status' => 'published']);
        Audit::log('module.published', $module, ['title' => $module->title]);

        return back()->with('success', 'Modul berhasil diterbitkan.');
    }

    public function archive(TrainingModule $module)
    {
        Gate::authorize('update', $module);
        app(LegacyModuleAuthoringGuard::class)->assertMutable($module);

        $module->update(['status' => 'archived']);
        Audit::log('module.archived', $module, ['title' => $module->title]);

        return back()->with('success', 'Modul berhasil diarsipkan.');
    }

    public function destroy(TrainingModule $module)
    {
        Gate::authorize('delete', $module);
        app(LegacyModuleAuthoringGuard::class)->assertMutable($module);

        $module->delete();
        Audit::log('module.deleted', null, ['title' => $module->title]);

        return redirect()->route('platform.modules.index')->with('success', 'Modul berhasil dihapus.');
    }

    private function assertPublishable(TrainingModule $module): void
    {
        $errors = app(AssessmentLifecycle::class)->bindingErrors($module);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
