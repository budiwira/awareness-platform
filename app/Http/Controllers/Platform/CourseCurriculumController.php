<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\Course\CloneLegacyCaseStudyRequest;
use App\Http\Requests\Platform\Course\ReorderCourseCaseStudyChildrenRequest;
use App\Http\Requests\Platform\Course\ReorderCourseModulesRequest;
use App\Http\Requests\Platform\Course\ReorderCourseQuizQuestionsRequest;
use App\Http\Requests\Platform\Course\ReorderLearningItemsRequest;
use App\Http\Requests\Platform\Course\StoreCourseCaseStudySceneRequest;
use App\Http\Requests\Platform\Course\StoreCourseModuleRequest;
use App\Http\Requests\Platform\Course\StoreCourseQuizQuestionRequest;
use App\Http\Requests\Platform\Course\StoreLearningItemRequest;
use App\Http\Requests\Platform\Course\UpdateArticleItemRequest;
use App\Http\Requests\Platform\Course\UpdateCourseCaseStudyQualitiesRequest;
use App\Http\Requests\Platform\Course\UpdateCourseCaseStudyRequest;
use App\Http\Requests\Platform\Course\UpdateCourseCaseStudySceneRequest;
use App\Http\Requests\Platform\Course\UpdateCourseModuleRequest;
use App\Http\Requests\Platform\Course\UpdateCourseQuizQuestionRequest;
use App\Http\Requests\Platform\Course\UpdateCourseQuizRequest;
use App\Http\Requests\Platform\Course\UpdateVideoItemRequest;
use App\Http\Requests\Platform\Course\UpsertCourseCaseStudyOptionRequest;
use App\Models\CaseStudy;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Services\CourseAuthoringReadModel;
use App\Services\CourseAuthoringService;
use App\Services\CourseCaseStudyAuthoringService;
use App\Services\CourseReadinessService;
use App\Services\CurriculumOrderingService;
use App\Services\LegacyCaseStudyCloneService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class CourseCurriculumController extends Controller
{
    public function __construct(
        private readonly CourseAuthoringService $authoring,
        private readonly CourseCaseStudyAuthoringService $caseStudies,
        private readonly CurriculumOrderingService $ordering,
        private readonly CourseAuthoringReadModel $readModels,
        private readonly LegacyCaseStudyCloneService $legacyCaseStudies,
        private readonly CourseReadinessService $readiness,
    ) {}

    public function show(Request $request, Course $course): Response
    {
        Gate::forUser($request->user())->authorize('view', $course);
        $course->load(['currentDraftVersion', 'currentPublishedVersion']);
        $version = $course->currentDraftVersion ?? $course->currentPublishedVersion;
        abort_unless($version instanceof CourseVersion, 404);

        return Inertia::render('Platform/Courses/Curriculum', [
            'course' => $this->readModels->overview($request->user(), $course),
            'curriculum' => $this->readModels->curriculum($request->user(), $course, $version),
            'readiness' => $version->state === 'draft'
                ? $this->readiness->assess($request->user(), $version)
                : null,
            'legacyCaseStudies' => $version->state === 'draft'
                ? CaseStudy::query()
                    ->select(['id', 'title', 'difficulty', 'duration_minutes', 'status'])
                    ->orderBy('title')
                    ->get()
                    ->map(fn (CaseStudy $caseStudy): array => [
                        'id' => $caseStudy->id,
                        'title' => $caseStudy->title,
                        'difficulty' => $caseStudy->difficulty,
                        'duration_minutes' => $caseStudy->duration_minutes,
                        'status' => $caseStudy->status,
                    ])->all()
                : [],
        ]);
    }

    public function storeModule(StoreCourseModuleRequest $request, Course $course): RedirectResponse
    {
        $this->authoring->createModule($request->user(), $course, $request->validated());

        return $this->back('Modul berhasil ditambahkan.');
    }

    public function updateModule(UpdateCourseModuleRequest $request, Course $course, int $module): RedirectResponse
    {
        $this->authoring->updateModule($request->user(), $course, $module, $request->validated());

        return $this->back('Modul berhasil diperbarui.');
    }

    public function destroyModule(Request $request, Course $course, int $module): RedirectResponse
    {
        $this->authoring->deleteModule($request->user(), $course, $module);

        return $this->back('Modul berhasil dihapus.');
    }

    public function reorderModules(ReorderCourseModulesRequest $request, Course $course): RedirectResponse
    {
        $version = $this->authoring->currentDraft($request->user(), $course);
        $this->ordering->reorderModules($request->user(), $version, $request->validated('module_ids'));

        return $this->back('Urutan modul berhasil diperbarui.');
    }

    public function storeItem(StoreLearningItemRequest $request, Course $course, int $module): RedirectResponse
    {
        $this->authoring->createLearningItem($request->user(), $course, $module, $request->validated());

        return $this->back('Learning Item berhasil ditambahkan.');
    }

    public function cloneLegacyCaseStudy(CloneLegacyCaseStudyRequest $request, Course $course, int $module): RedirectResponse
    {
        $source = CaseStudy::query()->findOrFail($request->integer('source_case_study_id'));
        $this->legacyCaseStudies->clone($request->user(), $source, $course, $module);

        return $this->back('Case Study legacy berhasil di-clone ke draf Course.');
    }

    public function updateArticle(UpdateArticleItemRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->authoring->updateArticle($request->user(), $course, $module, $item, $request->validated());

        return $this->back('Artikel berhasil diperbarui.');
    }

    public function updateVideo(UpdateVideoItemRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->authoring->updateVideo($request->user(), $course, $module, $item, $request->validated());

        return $this->back('Video berhasil diperbarui.');
    }

    public function updateQuiz(UpdateCourseQuizRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->authoring->updateQuiz($request->user(), $course, $module, $item, $request->validated());

        return $this->back('Quiz berhasil diperbarui.');
    }

    public function updateCaseStudy(UpdateCourseCaseStudyRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->caseStudies->updateContent($request->user(), $course, $module, $item, $request->validated());

        return $this->back('Case Study berhasil diperbarui.');
    }

    public function storeCaseStudyScene(StoreCourseCaseStudySceneRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->caseStudies->createScene($request->user(), $course, $module, $item, $request->validated());

        return $this->back('Adegan Case Study berhasil ditambahkan.');
    }

    public function updateCaseStudyScene(UpdateCourseCaseStudySceneRequest $request, Course $course, int $module, int $item, int $scene): RedirectResponse
    {
        $this->caseStudies->updateScene($request->user(), $course, $module, $item, $scene, $request->validated());

        return $this->back('Adegan Case Study berhasil diperbarui.');
    }

    public function destroyCaseStudyScene(Request $request, Course $course, int $module, int $item, int $scene): RedirectResponse
    {
        $this->caseStudies->deleteScene($request->user(), $course, $module, $item, $scene);

        return $this->back('Adegan Case Study berhasil dihapus.');
    }

    public function reorderCaseStudyScenes(ReorderCourseCaseStudyChildrenRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->caseStudies->reorderScenes($request->user(), $course, $module, $item, $request->validated('scene_ids'));

        return $this->back('Urutan adegan Case Study berhasil diperbarui.');
    }

    public function storeCaseStudyOption(UpsertCourseCaseStudyOptionRequest $request, Course $course, int $module, int $item, int $scene): RedirectResponse
    {
        $this->caseStudies->createOption($request->user(), $course, $module, $item, $scene, $request->validated());

        return $this->back('Opsi Case Study berhasil ditambahkan.');
    }

    public function updateCaseStudyOption(UpsertCourseCaseStudyOptionRequest $request, Course $course, int $module, int $item, int $scene, int $option): RedirectResponse
    {
        $this->caseStudies->updateOption($request->user(), $course, $module, $item, $scene, $option, $request->validated());

        return $this->back('Opsi Case Study berhasil diperbarui.');
    }

    public function destroyCaseStudyOption(Request $request, Course $course, int $module, int $item, int $scene, int $option): RedirectResponse
    {
        $this->caseStudies->deleteOption($request->user(), $course, $module, $item, $scene, $option);

        return $this->back('Opsi Case Study berhasil dihapus.');
    }

    public function reorderCaseStudyOptions(ReorderCourseCaseStudyChildrenRequest $request, Course $course, int $module, int $item, int $scene): RedirectResponse
    {
        $this->caseStudies->reorderOptions($request->user(), $course, $module, $item, $scene, $request->validated('option_ids'));

        return $this->back('Urutan opsi Case Study berhasil diperbarui.');
    }

    public function updateCaseStudyQualities(UpdateCourseCaseStudyQualitiesRequest $request, Course $course, int $module, int $item, int $scene): RedirectResponse
    {
        $this->caseStudies->changeOptionQualities($request->user(), $course, $module, $item, $scene, $request->validated('qualities'));

        return $this->back('Kualitas opsi Case Study berhasil diperbarui.');
    }

    public function destroyItem(Request $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->authoring->deleteLearningItem($request->user(), $course, $module, $item);

        return $this->back('Learning Item berhasil dihapus.');
    }

    public function reorderItems(ReorderLearningItemsRequest $request, Course $course, int $module): RedirectResponse
    {
        [, $resolvedModule] = $this->authoring->draftModule($request->user(), $course, $module);
        $this->ordering->reorderLearningItems($request->user(), $resolvedModule, $request->validated('learning_item_ids'));

        return $this->back('Urutan Learning Item berhasil diperbarui.');
    }

    public function storeQuestion(StoreCourseQuizQuestionRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->authoring->createQuestion($request->user(), $course, $module, $item, $request->validated());

        return $this->back('Pertanyaan Quiz berhasil ditambahkan.');
    }

    public function updateQuestion(UpdateCourseQuizQuestionRequest $request, Course $course, int $module, int $item, int $question): RedirectResponse
    {
        $this->authoring->updateQuestion($request->user(), $course, $module, $item, $question, $request->validated());

        return $this->back('Pertanyaan Quiz berhasil diperbarui.');
    }

    public function destroyQuestion(Request $request, Course $course, int $module, int $item, int $question): RedirectResponse
    {
        $this->authoring->deleteQuestion($request->user(), $course, $module, $item, $question);

        return $this->back('Pertanyaan Quiz berhasil dihapus.');
    }

    public function reorderQuestions(ReorderCourseQuizQuestionsRequest $request, Course $course, int $module, int $item): RedirectResponse
    {
        $this->authoring->reorderQuestions($request->user(), $course, $module, $item, $request->validated('question_ids'));

        return $this->back('Urutan pertanyaan Quiz berhasil diperbarui.');
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->back()->with('success', $message);
    }
}
