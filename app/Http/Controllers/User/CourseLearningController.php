<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\CourseAssignment;
use App\Services\CourseCompletionService;
use App\Services\CourseLearnerReadModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CourseLearningController extends Controller
{
    public function __construct(
        private readonly CourseLearnerReadModel $readModel,
        private readonly CourseCompletionService $completion,
    ) {}

    public function index(Request $request): Response
    {
        return Inertia::render('User/Courses/Index', [
            'assignments' => $this->readModel->assignments($request->user()),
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
}
