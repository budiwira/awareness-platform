<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\LearningPathAssignment;
use App\Services\LearningPathAssignmentReadModel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LearningPathController extends Controller
{
    public function show(Request $request, LearningPathAssignment $learningPathAssignment, LearningPathAssignmentReadModel $readModel): Response
    {
        return Inertia::render('User/LearningPaths/Show', [
            'path' => $readModel->learnerDetail($request->user(), $learningPathAssignment),
            'error' => null,
        ]);
    }

    public function continue(Request $request, LearningPathAssignment $learningPathAssignment, LearningPathAssignmentReadModel $readModel): RedirectResponse
    {
        $courseAssignmentId = $readModel->continueAssignment($request->user(), $learningPathAssignment);
        if ($courseAssignmentId === null) {
            return back()->with('error', 'Path memerlukan perhatian administrator atau sudah selesai.');
        }

        return redirect()->route('user.courses.continue', $courseAssignmentId);
    }
}
