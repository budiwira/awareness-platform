<?php

use App\Enums\UserRole;
use App\Http\Controllers\CtfEventLeaderboardController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PhishingTrapController;
use App\Http\Controllers\Platform\AwarenessTaxonomyController as PlatformAwarenessTaxonomyController;
use App\Http\Controllers\Platform\BillingRequestController as PlatformBillingRequestController;
use App\Http\Controllers\Platform\CaseStudyController as PlatformCaseController;
use App\Http\Controllers\Platform\CourseController as PlatformCourseController;
use App\Http\Controllers\Platform\CourseCurriculumController as PlatformCourseCurriculumController;
use App\Http\Controllers\Platform\CourseGovernanceController as PlatformCourseGovernanceController;
use App\Http\Controllers\Platform\CourseMediaController as PlatformCourseMediaController;
use App\Http\Controllers\Platform\CoursePreviewController as PlatformCoursePreviewController;
use App\Http\Controllers\Platform\CtfChallengeController as PlatformCtfController;
use App\Http\Controllers\Platform\LearningPathController as PlatformLearningPathController;
use App\Http\Controllers\Platform\MediaController as PlatformMediaController;
use App\Http\Controllers\Platform\PackageController as PlatformPackageController;
use App\Http\Controllers\Platform\PackageCourseController as PlatformPackageCourseController;
use App\Http\Controllers\Platform\QuizController as PlatformQuizController;
use App\Http\Controllers\Platform\TenantController as PlatformTenantController;
use App\Http\Controllers\Platform\TrainingModuleController as PlatformModuleController;
use App\Http\Controllers\Platform\TtxScenarioController as PlatformTtxScenarioController;
use App\Http\Controllers\Platform\UserAccessController as PlatformUserAccessController;
use App\Http\Controllers\Platform\UserController as PlatformUserController;
use App\Http\Controllers\PlatformReportController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Tenant\AwarenessProgramController as TenantAwarenessProgramController;
use App\Http\Controllers\Tenant\BillingController as TenantBillingController;
use App\Http\Controllers\Tenant\CourseAssignmentController as TenantCourseAssignmentController;
use App\Http\Controllers\Tenant\CourseTargetedRemediationController as TenantCourseTargetedRemediationController;
use App\Http\Controllers\Tenant\CtfAnalyticsController as TenantCtfAnalyticsController;
use App\Http\Controllers\Tenant\CtfEventAnalyticsController as TenantCtfEventAnalyticsController;
use App\Http\Controllers\Tenant\CtfEventController as TenantCtfEventController;
use App\Http\Controllers\Tenant\LearningPathAssignmentController as TenantLearningPathAssignmentController;
use App\Http\Controllers\Tenant\LearningPathCatalogueController as TenantLearningPathCatalogueController;
use App\Http\Controllers\Tenant\ModuleAssignmentController as TenantAssignmentController;
use App\Http\Controllers\Tenant\OrganizationController as TenantOrganizationController;
use App\Http\Controllers\Tenant\PhishingCampaignController as TenantPhishingController;
use App\Http\Controllers\Tenant\TrialOnboardingController;
use App\Http\Controllers\Tenant\TtxController as TenantTtxController;
use App\Http\Controllers\Tenant\TtxExerciseController as TenantTtxExerciseController;
use App\Http\Controllers\Tenant\TtxScenarioCatalogController as TenantTtxScenarioCatalogController;
use App\Http\Controllers\Tenant\TtxSessionController as TenantTtxSessionController;
use App\Http\Controllers\Tenant\UserController as TenantUserController;
use App\Http\Controllers\TenantReportController;
use App\Http\Controllers\User\AwarenessProgramController as UserAwarenessProgramController;
use App\Http\Controllers\User\BadgeController;
use App\Http\Controllers\User\CaseStudyController as UserCaseController;
use App\Http\Controllers\User\CourseCaseStudyController as UserCourseCaseStudyController;
use App\Http\Controllers\User\CourseLearningController as UserCourseLearningController;
use App\Http\Controllers\User\CourseQuizController as UserCourseQuizController;
use App\Http\Controllers\User\CtfController as UserCtfController;
use App\Http\Controllers\User\CtfEventController as UserCtfEventController;
use App\Http\Controllers\User\CtfLeaderboardController as UserCtfLeaderboardController;
use App\Http\Controllers\User\DashboardController as UserDashboardController;
use App\Http\Controllers\User\LeaderboardController;
use App\Http\Controllers\User\LearningEvidenceController as UserLearningEvidenceController;
use App\Http\Controllers\User\LearningPathController as UserLearningPathController;
use App\Http\Controllers\User\ModuleQuizController as UserQuizController;
use App\Http\Controllers\User\MyScoreController as UserScoreController;
use App\Http\Controllers\User\MyTrainingController as UserTrainingController;
use App\Http\Controllers\User\TtxSessionController as UserTtxSessionController;
use App\Http\Middleware\EnsureTrialEmailIsVerified;
use App\Http\Middleware\EnsureTrialOnboardingIsComplete;
use App\Models\CaseParticipation;
use App\Models\CourseAssignment;
use App\Models\ModuleAssignment;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Models\QuizAttempt;
use App\Models\Tenant;
use App\Models\TtxScore;
use App\Models\User;
use App\Services\TenantEntitlement;
use App\Support\Scoring\AwarenessScore;
use App\Support\Scoring\CtfAwarenessProjection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Public/Landing');
})->name('landing');

// Public phishing trap
Route::get('/phish/{token}', [PhishingTrapController::class, 'show'])->name('phishing.trap');

Route::middleware(['auth', EnsureTrialEmailIsVerified::class, EnsureTrialOnboardingIsComplete::class])->group(function () {
    Route::get('/onboarding', [TrialOnboardingController::class, 'show'])->name('trial.onboarding.show');
    Route::post('/onboarding', [TrialOnboardingController::class, 'store'])->name('trial.onboarding.store');

    // Session read model is available to assigned participants as well as facilitators.
    Route::get('/ttx/sessions/{session}', [TenantTtxSessionController::class, 'show'])->name('tenant.ttx.sessions.show');
    // Facilitator console (Inertia page, not JSON).
    Route::get('/ttx/sessions/{session}/console', [TenantTtxSessionController::class, 'console'])->name('tenant.ttx.sessions.console');
    // Assigned non-facilitator participant workspace (Inertia page, not JSON).
    Route::get('/ttx/sessions/{session}/workspace', [TenantTtxSessionController::class, 'workspace'])->name('tenant.ttx.sessions.workspace');
    Route::get('/ttx/sessions/{session}/debrief', [TenantTtxSessionController::class, 'debrief'])->name('tenant.ttx.sessions.debrief');
    Route::get('/ttx/sessions/{session}/result', [TenantTtxSessionController::class, 'result'])->name('tenant.ttx.sessions.result');
    Route::get('/ttx/sessions/{session}/participant-result', [TenantTtxSessionController::class, 'participantResult'])->name('tenant.ttx.sessions.participant-result');
    Route::get('/platform/media/{filename}', [PlatformMediaController::class, 'serve'])->name('platform.media.serve');
    Route::get('/course-media/{asset}', [PlatformCourseMediaController::class, 'show'])->whereNumber('asset')->name('course-media.show');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.readAll');

    Route::get('/dashboard', function (Request $request) {
        Log::info('DASHBOARD_CLOSURE', ['uid' => $request->user()?->id]);

        return match ($request->user()->role) {
            UserRole::SuperAdmin => redirect()->route('platform.dashboard'),
            UserRole::TenantAdmin => redirect()->route('tenant.dashboard'),
            UserRole::User => redirect()->route('user.dashboard'),
        };
    })->name('dashboard');

    Route::middleware('can:access-platform-dashboard')
        ->prefix('platform')
        ->name('platform.')
        ->group(function () {
            Route::get('/dashboard', [PlatformReportController::class, 'dashboard'])->name('dashboard');
            Route::get('/courses', [PlatformCourseController::class, 'index'])->name('courses.index');
            Route::post('/courses', [PlatformCourseController::class, 'store'])->name('courses.store');
            Route::get('/courses/{course}', [PlatformCourseController::class, 'show'])->name('courses.show');
            Route::post('/courses/{course}/draft', [PlatformCourseController::class, 'createDraft'])->name('courses.draft.store');
            Route::patch('/courses/{course}/draft', [PlatformCourseController::class, 'updateDraft'])->name('courses.draft.update');
            Route::get('/courses/{course}/readiness', [PlatformCourseController::class, 'readiness'])->name('courses.readiness');
            Route::post('/courses/{course}/publish', [PlatformCourseController::class, 'publish'])->name('courses.publish');
            Route::post('/courses/{course}/retire', [PlatformCourseController::class, 'retire'])->name('courses.retire');
            Route::get('/courses/{course}/curriculum', [PlatformCourseCurriculumController::class, 'show'])->name('courses.curriculum.show');
            Route::get('/courses/{course}/settings', [PlatformCourseController::class, 'settings'])->name('courses.settings');
            Route::get('/courses/{course}/awareness', [PlatformCourseController::class, 'awareness'])->name('courses.awareness.show');
            Route::put('/courses/{course}/awareness', [PlatformCourseController::class, 'updateAwareness'])->name('courses.awareness.update');
            Route::get('/courses/{course}/governance', [PlatformCourseGovernanceController::class, 'show'])->name('courses.governance.show');
            Route::put('/courses/{course}/governance', [PlatformCourseGovernanceController::class, 'update'])->name('courses.governance.update');
            Route::get('/courses/{course}/versions/{version}/preview', [PlatformCoursePreviewController::class, 'show'])->whereNumber('version')->name('courses.preview.show');
            Route::post('/courses/{course}/versions/{version}/preview/view', [PlatformCoursePreviewController::class, 'view'])->whereNumber('version')->name('courses.preview.view');
            Route::post('/courses/{course}/versions/{version}/preview/reset', [PlatformCoursePreviewController::class, 'reset'])->whereNumber('version')->name('courses.preview.reset');
            Route::post('/courses/{course}/versions/{version}/preview/items/{item}/article/complete', [PlatformCoursePreviewController::class, 'completeArticle'])->whereNumber(['version', 'item'])->name('courses.preview.article.complete');
            Route::post('/courses/{course}/versions/{version}/preview/items/{item}/video/session', [PlatformCoursePreviewController::class, 'startVideo'])->whereNumber(['version', 'item'])->name('courses.preview.video.session');
            Route::post('/courses/{course}/versions/{version}/preview/items/{item}/video/events', [PlatformCoursePreviewController::class, 'recordVideo'])->whereNumber(['version', 'item'])->middleware('throttle:120,1')->name('courses.preview.video.events');
            Route::post('/courses/{course}/versions/{version}/preview/items/{item}/quiz/start', [PlatformCoursePreviewController::class, 'startQuiz'])->whereNumber(['version', 'item'])->name('courses.preview.quiz.start');
            Route::post('/courses/{course}/versions/{version}/preview/items/{item}/quiz/submit', [PlatformCoursePreviewController::class, 'submitQuiz'])->whereNumber(['version', 'item'])->name('courses.preview.quiz.submit');
            Route::post('/courses/{course}/versions/{version}/preview/items/{item}/quiz/review', [PlatformCoursePreviewController::class, 'reviewQuiz'])->whereNumber(['version', 'item'])->name('courses.preview.quiz.review');
            Route::post('/courses/{course}/versions/{version}/preview/items/{item}/case-study/submit', [PlatformCoursePreviewController::class, 'submitCaseStudy'])->whereNumber(['version', 'item'])->name('courses.preview.case-study.submit');
            Route::post('/courses/{course}/modules', [PlatformCourseCurriculumController::class, 'storeModule'])->name('courses.modules.store');
            Route::put('/courses/{course}/modules/reorder', [PlatformCourseCurriculumController::class, 'reorderModules'])->name('courses.modules.reorder');
            Route::patch('/courses/{course}/modules/{module}', [PlatformCourseCurriculumController::class, 'updateModule'])->whereNumber('module')->name('courses.modules.update');
            Route::delete('/courses/{course}/modules/{module}', [PlatformCourseCurriculumController::class, 'destroyModule'])->whereNumber('module')->name('courses.modules.destroy');
            Route::post('/courses/{course}/modules/{module}/items', [PlatformCourseCurriculumController::class, 'storeItem'])->whereNumber('module')->name('courses.items.store');
            Route::post('/courses/{course}/modules/{module}/case-study/imports/legacy', [PlatformCourseCurriculumController::class, 'cloneLegacyCaseStudy'])->whereNumber('module')->name('courses.items.case-study.legacy-clone.store');
            Route::put('/courses/{course}/modules/{module}/items/reorder', [PlatformCourseCurriculumController::class, 'reorderItems'])->whereNumber('module')->name('courses.items.reorder');
            Route::patch('/courses/{course}/modules/{module}/items/{item}/article', [PlatformCourseCurriculumController::class, 'updateArticle'])->whereNumber(['module', 'item'])->name('courses.items.article.update');
            Route::patch('/courses/{course}/modules/{module}/items/{item}/video', [PlatformCourseCurriculumController::class, 'updateVideo'])->whereNumber(['module', 'item'])->name('courses.items.video.update');
            Route::patch('/courses/{course}/modules/{module}/items/{item}/quiz', [PlatformCourseCurriculumController::class, 'updateQuiz'])->whereNumber(['module', 'item'])->name('courses.items.quiz.update');
            Route::patch('/courses/{course}/modules/{module}/items/{item}/case-study', [PlatformCourseCurriculumController::class, 'updateCaseStudy'])->whereNumber(['module', 'item'])->name('courses.items.case-study.update');
            Route::post('/courses/{course}/modules/{module}/items/{item}/case-study/scenes', [PlatformCourseCurriculumController::class, 'storeCaseStudyScene'])->whereNumber(['module', 'item'])->name('courses.items.case-study.scenes.store');
            Route::put('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/reorder', [PlatformCourseCurriculumController::class, 'reorderCaseStudyScenes'])->whereNumber(['module', 'item'])->name('courses.items.case-study.scenes.reorder');
            Route::patch('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/{scene}', [PlatformCourseCurriculumController::class, 'updateCaseStudyScene'])->whereNumber(['module', 'item', 'scene'])->name('courses.items.case-study.scenes.update');
            Route::delete('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/{scene}', [PlatformCourseCurriculumController::class, 'destroyCaseStudyScene'])->whereNumber(['module', 'item', 'scene'])->name('courses.items.case-study.scenes.destroy');
            Route::post('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/{scene}/options', [PlatformCourseCurriculumController::class, 'storeCaseStudyOption'])->whereNumber(['module', 'item', 'scene'])->name('courses.items.case-study.options.store');
            Route::put('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/{scene}/options/reorder', [PlatformCourseCurriculumController::class, 'reorderCaseStudyOptions'])->whereNumber(['module', 'item', 'scene'])->name('courses.items.case-study.options.reorder');
            Route::put('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/{scene}/options/qualities', [PlatformCourseCurriculumController::class, 'updateCaseStudyQualities'])->whereNumber(['module', 'item', 'scene'])->name('courses.items.case-study.options.qualities');
            Route::patch('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/{scene}/options/{option}', [PlatformCourseCurriculumController::class, 'updateCaseStudyOption'])->whereNumber(['module', 'item', 'scene', 'option'])->name('courses.items.case-study.options.update');
            Route::delete('/courses/{course}/modules/{module}/items/{item}/case-study/scenes/{scene}/options/{option}', [PlatformCourseCurriculumController::class, 'destroyCaseStudyOption'])->whereNumber(['module', 'item', 'scene', 'option'])->name('courses.items.case-study.options.destroy');
            Route::delete('/courses/{course}/modules/{module}/items/{item}', [PlatformCourseCurriculumController::class, 'destroyItem'])->whereNumber(['module', 'item'])->name('courses.items.destroy');
            Route::post('/courses/{course}/modules/{module}/items/{item}/questions', [PlatformCourseCurriculumController::class, 'storeQuestion'])->whereNumber(['module', 'item'])->name('courses.questions.store');
            Route::put('/courses/{course}/modules/{module}/items/{item}/questions/reorder', [PlatformCourseCurriculumController::class, 'reorderQuestions'])->whereNumber(['module', 'item'])->name('courses.questions.reorder');
            Route::patch('/courses/{course}/modules/{module}/items/{item}/questions/{question}', [PlatformCourseCurriculumController::class, 'updateQuestion'])->whereNumber(['module', 'item', 'question'])->name('courses.questions.update');
            Route::delete('/courses/{course}/modules/{module}/items/{item}/questions/{question}', [PlatformCourseCurriculumController::class, 'destroyQuestion'])->whereNumber(['module', 'item', 'question'])->name('courses.questions.destroy');
            Route::post('/courses/{course}/versions/{version}/media', [PlatformCourseMediaController::class, 'store'])->whereNumber('version')->name('courses.media.store');
            Route::get('/courses/{course}/versions/{version}/modules/{module}/items/{item}/captions', [PlatformCourseMediaController::class, 'captions'])->whereNumber(['version', 'module', 'item'])->name('courses.captions.index');
            Route::post('/courses/{course}/versions/{version}/modules/{module}/items/{item}/captions', [PlatformCourseMediaController::class, 'storeCaption'])->whereNumber(['version', 'module', 'item'])->name('courses.captions.store');
            Route::patch('/courses/{course}/versions/{version}/modules/{module}/items/{item}/captions/{caption}', [PlatformCourseMediaController::class, 'updateCaption'])->whereNumber(['version', 'module', 'item', 'caption'])->name('courses.captions.update');
            Route::delete('/courses/{course}/versions/{version}/modules/{module}/items/{item}/captions/{caption}', [PlatformCourseMediaController::class, 'destroyCaption'])->whereNumber(['version', 'module', 'item', 'caption'])->name('courses.captions.destroy');
            Route::get('/course-taxonomy', [PlatformAwarenessTaxonomyController::class, 'index'])->name('course-taxonomy.index');
            Route::post('/course-taxonomy/topics', [PlatformAwarenessTaxonomyController::class, 'storeTopic'])->name('course-taxonomy.topics.store');
            Route::patch('/course-taxonomy/topics/{topic}', [PlatformAwarenessTaxonomyController::class, 'updateTopic'])->name('course-taxonomy.topics.update');
            Route::patch('/course-taxonomy/topics/{topic}/status', [PlatformAwarenessTaxonomyController::class, 'setTopicStatus'])->name('course-taxonomy.topics.status');
            Route::post('/course-taxonomy/audiences', [PlatformAwarenessTaxonomyController::class, 'storeAudience'])->name('course-taxonomy.audiences.store');
            Route::patch('/course-taxonomy/audiences/{audience}', [PlatformAwarenessTaxonomyController::class, 'updateAudience'])->name('course-taxonomy.audiences.update');
            Route::patch('/course-taxonomy/audiences/{audience}/status', [PlatformAwarenessTaxonomyController::class, 'setAudienceStatus'])->name('course-taxonomy.audiences.status');
            Route::get('/learning-paths', [PlatformLearningPathController::class, 'index'])->name('learning-paths.index');
            Route::get('/learning-paths/create', [PlatformLearningPathController::class, 'create'])->name('learning-paths.create');
            Route::post('/learning-paths', [PlatformLearningPathController::class, 'store'])->name('learning-paths.store');
            Route::get('/learning-paths/{learningPath}/edit', [PlatformLearningPathController::class, 'edit'])->name('learning-paths.edit');
            Route::patch('/learning-paths/{learningPath}', [PlatformLearningPathController::class, 'update'])->name('learning-paths.update');
            Route::put('/learning-paths/{learningPath}/courses', [PlatformLearningPathController::class, 'syncCourses'])->name('learning-paths.courses.sync');
            Route::post('/learning-paths/{learningPath}/activate', [PlatformLearningPathController::class, 'activate'])->name('learning-paths.activate');
            Route::post('/learning-paths/{learningPath}/deactivate', [PlatformLearningPathController::class, 'deactivate'])->name('learning-paths.deactivate');
            Route::get('/ttx/scenarios', [PlatformTtxScenarioController::class, 'index'])->name('ttx.scenarios.index');
            Route::get('/ttx/scenarios/create', [PlatformTtxScenarioController::class, 'create'])->name('ttx.scenarios.create');
            Route::post('/ttx/scenarios', [PlatformTtxScenarioController::class, 'store'])->name('ttx.scenarios.store');
            Route::get('/ttx/scenarios/{template}/edit', [PlatformTtxScenarioController::class, 'edit'])->name('ttx.scenarios.edit');
            Route::put('/ttx/scenarios/{template}', [PlatformTtxScenarioController::class, 'update'])->name('ttx.scenarios.update');
            Route::post('/ttx/scenarios/{template}/draft', [PlatformTtxScenarioController::class, 'createDraft'])->name('ttx.scenarios.draft.create');
            Route::delete('/ttx/scenarios/{template}/draft', [PlatformTtxScenarioController::class, 'discardDraft'])->name('ttx.scenarios.draft.discard');
            Route::post('/ttx/scenarios/{template}/publish', [PlatformTtxScenarioController::class, 'publish'])->name('ttx.scenarios.publish');
            Route::post('/ttx/scenarios/{template}/archive', [PlatformTtxScenarioController::class, 'archive'])->name('ttx.scenarios.archive');
            Route::post('/ttx/scenarios/{template}/injects', [PlatformTtxScenarioController::class, 'storeInject'])->name('ttx.scenarios.injects.store');
            Route::post('/ttx/scenarios/{template}/injects/reorder', [PlatformTtxScenarioController::class, 'reorderInjects'])->name('ttx.scenarios.injects.reorder');
            Route::put('/ttx/scenarios/{template}/injects/{inject}', [PlatformTtxScenarioController::class, 'updateInject'])->name('ttx.scenarios.injects.update');
            Route::delete('/ttx/scenarios/{template}/injects/{inject}', [PlatformTtxScenarioController::class, 'archiveInject'])->name('ttx.scenarios.injects.archive');

            // Route Tenants
            Route::get('/tenants', [PlatformTenantController::class, 'index'])->name('tenants.index');
            Route::post('/tenants', [PlatformTenantController::class, 'store'])->name('tenants.store');
            Route::post('/tenants/set-package', [PlatformTenantController::class, 'setPackage'])->name('tenants.set-package');
            Route::get('/tenants/{tenant}/user-access', [PlatformUserAccessController::class, 'show'])->name('tenants.user-access.show');
            Route::post('/tenants/{tenant}/user-access', [PlatformUserAccessController::class, 'update'])->name('tenants.user-access.update');

            // Route Modules
            Route::get('/modules', [PlatformModuleController::class, 'index'])->name('modules.index');
            Route::get('/modules/create', [PlatformModuleController::class, 'create'])->name('modules.create');
            Route::post('/modules', [PlatformModuleController::class, 'store'])->name('modules.store');
            Route::get('/modules/{module}', [PlatformModuleController::class, 'show'])->name('modules.show');
            Route::get('/modules/{module}/edit', [PlatformModuleController::class, 'edit'])->name('modules.edit');
            Route::patch('/modules/{module}', [PlatformModuleController::class, 'update'])->name('modules.update');
            Route::post('/modules/{module}/publish', [PlatformModuleController::class, 'publish'])->name('modules.publish');
            Route::post('/modules/{module}/archive', [PlatformModuleController::class, 'archive'])->name('modules.archive');
            Route::delete('/modules/{module}', [PlatformModuleController::class, 'destroy'])->name('modules.destroy');

            // Media upload/serve untuk rich content editor
            Route::post('/modules/{module}/media', [PlatformMediaController::class, 'store'])->name('modules.media.store');
            Route::post('/media', [PlatformMediaController::class, 'storeGeneric'])->name('media.store');

            // Route Quizzes
            Route::get('/quizzes', [PlatformQuizController::class, 'index'])->name('quizzes.index');
            Route::post('/quizzes', [PlatformQuizController::class, 'store'])->name('quizzes.store');
            Route::get('/quizzes/{quiz}', [PlatformQuizController::class, 'show'])->name('quizzes.show');
            Route::post('/quizzes/{quiz}/questions', [PlatformQuizController::class, 'storeQuestion'])->name('quizzes.questions.store');

            // Route Cases
            Route::get('/cases', [PlatformCaseController::class, 'index'])->name('cases.index');
            Route::post('/cases', [PlatformCaseController::class, 'store'])->name('cases.store');
            Route::get('/cases/{caseStudy}', [PlatformCaseController::class, 'show'])->name('cases.show');
            Route::post('/cases/{caseStudy}/scenes', [PlatformCaseController::class, 'storeScene'])->name('cases.scenes.store');
            Route::post('/cases/{caseStudy}/publish', [PlatformCaseController::class, 'publish'])->name('cases.publish');
            Route::post('/cases/{caseStudy}/archive', [PlatformCaseController::class, 'archive'])->name('cases.archive');

            // Route CTF
            Route::get('/ctf', [PlatformCtfController::class, 'index'])->name('ctf.index');
            Route::get('/ctf/create', [PlatformCtfController::class, 'create'])->name('ctf.create');
            Route::post('/ctf', [PlatformCtfController::class, 'store'])->name('ctf.store');
            Route::get('/ctf/{challenge}/edit', [PlatformCtfController::class, 'edit'])->name('ctf.edit');
            Route::patch('/ctf/{challenge}/versions/{version}', [PlatformCtfController::class, 'updateDraft'])->whereNumber('version')->name('ctf.versions.update');
            Route::post('/ctf/{challenge}/drafts', [PlatformCtfController::class, 'createDraft'])->name('ctf.drafts.store');
            Route::post('/ctf/{challenge}/versions/{version}/publish', [PlatformCtfController::class, 'publish'])->whereNumber('version')->name('ctf.versions.publish');
            Route::post('/ctf/{challenge}/archive', [PlatformCtfController::class, 'archive'])->name('ctf.archive');

            // Route Reports
            Route::get('/reports', [PlatformReportController::class, 'reports'])->name('reports');

            // Route Packages
            Route::get('/packages', [PlatformPackageController::class, 'index'])->name('packages.index');
            Route::post('/packages', [PlatformPackageController::class, 'store'])->name('packages.store');
            Route::put('/packages/{package}', [PlatformPackageController::class, 'update'])->name('packages.update');
            Route::post('/packages/{package}/courses/{course}', [PlatformPackageCourseController::class, 'store'])->name('packages.courses.store');
            Route::delete('/packages/{package}/courses/{course}', [PlatformPackageCourseController::class, 'destroy'])->name('packages.courses.destroy');

            // Route Billing Requests
            Route::get('/billing/requests', [PlatformBillingRequestController::class, 'index'])->name('billing.requests');
            Route::post('/billing/approve', [PlatformBillingRequestController::class, 'approve'])->name('billing.approve');
            Route::post('/billing/reject', [PlatformBillingRequestController::class, 'reject'])->name('billing.reject');

            // Route Users (cross-tenant)
            Route::get('/users', [PlatformUserController::class, 'index'])->name('users.index');
            Route::post('/users/destroy', [PlatformUserController::class, 'destroy'])->name('users.destroy');
        });

    Route::middleware('can:access-tenant-dashboard')
        ->prefix('tenant')
        ->name('tenant.')
        ->group(function () {
            Route::get('/dashboard', function (Request $request) {
                $tenantId = $request->user()->tenant_id;

                $users = User::where('tenant_id', $tenantId)->get();
                $assignments = ModuleAssignment::where('tenant_id', $tenantId)->get();
                $attempts = QuizAttempt::where('tenant_id', $tenantId)->whereNull('course_assignment_id')->get();
                $ctfProjection = app(CtfAwarenessProjection::class);
                $totalCtfAwarenessWeight = $ctfProjection->eligibleWeight();

                $gAssign = $assignments->groupBy('user_id');
                $gQuiz = $attempts->groupBy('user_id');
                $gCase = CaseParticipation::where('tenant_id', $tenantId)->get()->groupBy('user_id');
                $gCtfContribution = $ctfProjection->contributionsForUsers($tenantId, $users->pluck('id'))->groupBy('user_id');
                $gTtx = TtxScore::where('tenant_id', $tenantId)->get()->groupBy('user_id');
                $gPhishing = PhishingTarget::whereHas('campaign', function ($q) use ($tenantId) {
                    $q->where('tenant_id', $tenantId);
                })->get()->groupBy('user_id');

                $scorer = new AwarenessScore;
                $entitlement = $request->user()->tenant ? app(TenantEntitlement::class)->getEntitledFeatures($request->user()->tenant) : null;

                // Hitung awareness score per user
                $scores = $users->map(function ($u) use ($scorer, $gAssign, $gQuiz, $gCase, $gCtfContribution, $gTtx, $gPhishing, $totalCtfAwarenessWeight, $entitlement) {
                    $awareness = $scorer->compute(
                        $gAssign->get($u->id, collect()),
                        $gQuiz->get($u->id, collect()),
                        $gCase->get($u->id, collect()),
                        $gCtfContribution->get($u->id, collect()),
                        $gTtx->get($u->id, collect()),
                        $totalCtfAwarenessWeight,
                        $entitlement,
                        $gPhishing->get($u->id, collect())
                    );

                    return $awareness['overall'];
                });

                $avgScore = $scores->count() > 0 ? (int) round($scores->avg()) : 0;

                // Distribusi 4 tier
                $baik = $scores->filter(fn ($s) => $s >= 70)->count();
                $cukup = $scores->filter(fn ($s) => $s >= 40 && $s < 70)->count();
                $perluPerbaikan = $scores->filter(fn ($s) => $s > 0 && $s < 40)->count();
                $belumMengerjakan = $scores->filter(fn ($s) => $s === 0)->count();

                // % penugasan completed
                $completionRate = $assignments->count() > 0
                    ? (int) round($assignments->where('status', 'completed')->count() / $assignments->count() * 100)
                    : 0;

                // Phishing awareness stats (jika tenant punya fitur phishing)
                $phishingStats = null;
                $hasPhishing = $entitlement && in_array('phishing', $entitlement, true);
                if ($hasPhishing) {
                    $allTargets = PhishingTarget::whereHas('campaign', function ($q) use ($tenantId) {
                        $q->where('tenant_id', $tenantId);
                    })->get();

                    $clickedCount = $allTargets->where('status', 'clicked')->count();
                    $sentCount = $allTargets->whereIn('status', ['sent', 'clicked'])->count();
                    $avgClickRate = $sentCount > 0 ? (int) round(($clickedCount / $sentCount) * 100) : 0;

                    $campaignsCount = PhishingCampaign::where('tenant_id', $tenantId)->count();

                    // Users at risk: click rate > 50%
                    $atRiskUsers = $gPhishing->filter(function ($targets) {
                        $clicked = $targets->where('status', 'clicked')->count();
                        $total = $targets->count();

                        return $total > 0 && ($clicked / $total) > 0.5;
                    })->count();

                    $phishingStats = [
                        'avg_click_rate' => $avgClickRate,
                        'campaigns_sent' => $campaignsCount,
                        'users_at_risk' => $atRiskUsers,
                    ];
                }

                return Inertia::render('Tenant/Dashboard', [
                    'stats' => [
                        'total_users' => $users->count(),
                        'active_users' => $users->where('is_active', true)->count(),
                        'admins' => $users->where('role', UserRole::TenantAdmin->value)->count(),
                        'avg_awareness_score' => $avgScore,
                        'completion_rate' => $completionRate,
                        'tier_baik' => $baik,
                        'tier_cukup' => $cukup,
                        'tier_perlu_perbaikan' => $perluPerbaikan,
                        'tier_belum_mengerjakan' => $belumMengerjakan,
                    ],
                    'phishingStats' => $phishingStats,
                    'courseStats' => [
                        'active' => CourseAssignment::where('tenant_id', $tenantId)->whereIn('status', ['assigned', 'in_progress'])->count(),
                        'needs_attention' => CourseAssignment::where('tenant_id', $tenantId)->where('status', 'needs_attention')->count(),
                        'completed' => CourseAssignment::where('tenant_id', $tenantId)->where('status', 'completed')->count(),
                    ],
                ]);
            })->name('dashboard');

            // Organization & User Management
            Route::get('/users', [TenantUserController::class, 'index'])->name('users.index');
            Route::post('/users', [TenantUserController::class, 'store'])->name('users.store');
            Route::patch('/users/{user}', [TenantUserController::class, 'update'])->name('users.update');
            Route::post('/users/import', [TenantUserController::class, 'import'])->name('users.import');
            Route::get('/organization', [TenantOrganizationController::class, 'index'])->name('organization.index');
            Route::post('/organization/units', [TenantOrganizationController::class, 'storeUnit'])->name('organization.units.store');
            Route::patch('/organization/units/{unit}', [TenantOrganizationController::class, 'updateUnit'])->whereNumber('unit')->name('organization.units.update');
            Route::patch('/organization/units/{unit}/status', [TenantOrganizationController::class, 'setUnitStatus'])->whereNumber('unit')->name('organization.units.status');
            Route::put('/organization/members/{user}', [TenantOrganizationController::class, 'assignMembership'])->whereNumber('user')->name('organization.members.update');
            Route::delete('/organization/members/{user}', [TenantOrganizationController::class, 'removeMembership'])->whereNumber('user')->name('organization.members.destroy');
            // Route Assignments
            Route::get('/assignments', [TenantAssignmentController::class, 'index'])->name('assignments.index');
            Route::post('/assignments', [TenantAssignmentController::class, 'store'])->name('assignments.store');
            Route::patch('/assignments/{assignment}', [TenantAssignmentController::class, 'update'])->name('assignments.update');
            Route::get('/course-assignments', [TenantCourseAssignmentController::class, 'index'])->name('course-assignments.index');
            Route::post('/course-assignments', [TenantCourseAssignmentController::class, 'store'])->name('course-assignments.store');
            Route::get('/course-assignments/needs-attention', [TenantCourseAssignmentController::class, 'needsAttention'])->name('course-assignments.needs-attention');
            Route::post('/course-assignments/{courseAssignment}/items/{item}/targeted-remediations/review', [TenantCourseTargetedRemediationController::class, 'review'])->whereNumber('item')->name('targeted-remediations.review');
            Route::post('/course-assignments/{courseAssignment}/items/{item}/targeted-remediations', [TenantCourseTargetedRemediationController::class, 'store'])->whereNumber('item')->name('targeted-remediations.store');
            Route::get('/targeted-remediations/{courseTargetedRemediation}', [TenantCourseTargetedRemediationController::class, 'show'])->name('targeted-remediations.show');
            Route::post('/targeted-remediations/{courseTargetedRemediation}/cancel', [TenantCourseTargetedRemediationController::class, 'cancel'])->name('targeted-remediations.cancel');
            Route::get('/course-assignments/{courseAssignment}', [TenantCourseAssignmentController::class, 'show'])->name('course-assignments.show');
            Route::get('/course-assignments/{courseAssignment}/certificate', [TenantCourseAssignmentController::class, 'certificate'])->name('course-assignments.certificate');
            Route::post('/course-assignments/{courseAssignment}/items/{item}/quiz-attempt-grants', [TenantCourseAssignmentController::class, 'grantQuizAttempt'])->whereNumber('item')->name('course-assignments.quiz-attempt-grants.store');
            Route::patch('/course-assignments/{courseAssignment}/cancel', [TenantCourseAssignmentController::class, 'cancel'])->name('course-assignments.cancel');
            Route::get('/learning-paths', TenantLearningPathCatalogueController::class)->name('learning-paths.index');
            Route::get('/learning-path-assignments', [TenantLearningPathAssignmentController::class, 'index'])->name('learning-path-assignments.index');
            Route::post('/learning-path-assignments/review', [TenantLearningPathAssignmentController::class, 'review'])->name('learning-path-assignments.review');
            Route::post('/learning-path-assignments', [TenantLearningPathAssignmentController::class, 'store'])->name('learning-path-assignments.store');
            Route::get('/learning-path-assignments/{learningPathAssignment}', [TenantLearningPathAssignmentController::class, 'show'])->name('learning-path-assignments.show');
            Route::post('/learning-path-assignments/{learningPathAssignment}/cancel', [TenantLearningPathAssignmentController::class, 'cancel'])->name('learning-path-assignments.cancel');
            Route::get('/awareness-programs', [TenantAwarenessProgramController::class, 'index'])->name('awareness-programs.index');
            Route::get('/awareness-programs/create', [TenantAwarenessProgramController::class, 'create'])->name('awareness-programs.create');
            Route::post('/awareness-programs', [TenantAwarenessProgramController::class, 'store'])->name('awareness-programs.store');
            Route::get('/awareness-programs/{awarenessProgram}', [TenantAwarenessProgramController::class, 'show'])->name('awareness-programs.show');
            Route::put('/awareness-programs/{awarenessProgram}', [TenantAwarenessProgramController::class, 'update'])->name('awareness-programs.update');
            Route::post('/awareness-programs/{awarenessProgram}/schedule', [TenantAwarenessProgramController::class, 'schedule'])->name('awareness-programs.schedule');
            Route::post('/awareness-programs/{awarenessProgram}/complete', [TenantAwarenessProgramController::class, 'complete'])->name('awareness-programs.complete');
            Route::post('/awareness-programs/{awarenessProgram}/cancel', [TenantAwarenessProgramController::class, 'cancel'])->name('awareness-programs.cancel');
            Route::get('/reports/export', [TenantReportController::class, 'export'])->name('reports.export');
            Route::get('/reports/users/{user}', [TenantReportController::class, 'showUser'])->name('reports.users.show');
            Route::get('/reports/ctf', TenantCtfAnalyticsController::class)->name('reports.ctf');
            Route::get('/ctf/events', [TenantCtfEventController::class, 'index'])->name('ctf.events.index');
            Route::get('/ctf/events/create', [TenantCtfEventController::class, 'create'])->name('ctf.events.create');
            Route::post('/ctf/events', [TenantCtfEventController::class, 'store'])->name('ctf.events.store');
            Route::get('/ctf/events/{event}/analytics', TenantCtfEventAnalyticsController::class)->whereNumber('event')->name('ctf.events.analytics');
            Route::get('/ctf/events/{event}/leaderboard', CtfEventLeaderboardController::class)->whereNumber('event')->name('ctf.events.leaderboard');
            Route::get('/ctf/events/{event}', [TenantCtfEventController::class, 'show'])->whereNumber('event')->name('ctf.events.show');
            Route::get('/ctf/events/{event}/edit', [TenantCtfEventController::class, 'edit'])->whereNumber('event')->name('ctf.events.edit');
            Route::put('/ctf/events/{event}', [TenantCtfEventController::class, 'update'])->whereNumber('event')->name('ctf.events.update');
            Route::post('/ctf/events/{event}/challenges', [TenantCtfEventController::class, 'addChallenge'])->whereNumber('event')->name('ctf.events.challenges.store');
            Route::delete('/ctf/events/{event}/challenges/{eventChallenge}', [TenantCtfEventController::class, 'removeChallenge'])->whereNumber(['event', 'eventChallenge'])->name('ctf.events.challenges.destroy');
            Route::put('/ctf/events/{event}/challenges/reorder', [TenantCtfEventController::class, 'reorderChallenges'])->whereNumber('event')->name('ctf.events.challenges.reorder');
            Route::post('/ctf/events/{event}/participants', [TenantCtfEventController::class, 'addParticipant'])->whereNumber('event')->name('ctf.events.participants.store');
            Route::delete('/ctf/events/{event}/participants/{participant}', [TenantCtfEventController::class, 'removeParticipant'])->whereNumber(['event', 'participant'])->name('ctf.events.participants.destroy');
            Route::post('/ctf/events/{event}/teams', [TenantCtfEventController::class, 'createTeam'])->whereNumber('event')->name('ctf.events.teams.store');
            Route::put('/ctf/events/{event}/teams/{team}', [TenantCtfEventController::class, 'renameTeam'])->whereNumber(['event', 'team'])->name('ctf.events.teams.update');
            Route::delete('/ctf/events/{event}/teams/{team}', [TenantCtfEventController::class, 'removeTeam'])->whereNumber(['event', 'team'])->name('ctf.events.teams.destroy');
            Route::put('/ctf/events/{event}/participants/{participant}/team', [TenantCtfEventController::class, 'assignTeam'])->whereNumber(['event', 'participant'])->name('ctf.events.participants.team');
            Route::post('/ctf/events/{event}/schedule', [TenantCtfEventController::class, 'schedule'])->whereNumber('event')->name('ctf.events.schedule');
            Route::post('/ctf/events/{event}/cancel', [TenantCtfEventController::class, 'cancel'])->whereNumber('event')->name('ctf.events.cancel');
            Route::get('/reports', [TenantReportController::class, 'index'])->name('reports');

            // Route TTX
            Route::get('/ttx', [TenantTtxController::class, 'index'])->name('ttx.index');
            Route::get('/ttx/playbooks/{playbook}', [TenantTtxController::class, 'showPlaybook'])->name('ttx.playbooks.show');
            Route::get('/ttx/runbooks/{runbook}', [TenantTtxController::class, 'showRunbook'])->name('ttx.runbooks.show');
            Route::post('/ttx/playbooks', [TenantTtxController::class, 'storePlaybook'])->name('ttx.playbooks.store');
            Route::patch('/ttx/playbooks/{playbook}', [TenantTtxController::class, 'updatePlaybook'])->name('ttx.playbooks.update');
            Route::patch('/ttx/playbooks/{playbook}/deactivate', [TenantTtxController::class, 'deactivatePlaybook'])->name('ttx.playbooks.deactivate');
            Route::patch('/ttx/playbooks/{playbook}/reactivate', [TenantTtxController::class, 'reactivatePlaybook'])->name('ttx.playbooks.reactivate');
            Route::post('/ttx/runbooks', [TenantTtxController::class, 'storeRunbook'])->name('ttx.runbooks.store');

            // Route TTX Exercises & Teams
            Route::get('/ttx/scenarios', [TenantTtxScenarioCatalogController::class, 'index'])->name('ttx.scenarios.index');
            Route::post('/ttx/scenarios/{template}/instantiate', [TenantTtxScenarioCatalogController::class, 'instantiate'])->name('ttx.scenarios.instantiate');
            Route::get('/ttx/exercises', [TenantTtxExerciseController::class, 'index'])->name('ttx.exercises.index');
            Route::post('/ttx/exercises', [TenantTtxExerciseController::class, 'store'])->name('ttx.exercises.store');
            Route::get('/ttx/exercises/{exercise}', [TenantTtxExerciseController::class, 'show'])->name('ttx.exercises.show');
            Route::post('/ttx/exercises/{exercise}/teams', [TenantTtxExerciseController::class, 'storeTeam'])->name('ttx.teams.store');
            Route::post('/ttx/teams/{team}/members', [TenantTtxExerciseController::class, 'storeTeamMember'])->name('ttx.teams.members.store');

            // Advanced TTX Exercise Routes
            Route::post('/ttx/exercises/{exercise}/advance', [TenantTtxExerciseController::class, 'advance'])->name('ttx.exercises.advance');
            Route::post('/ttx/exercises/{exercise}/injects', [TenantTtxExerciseController::class, 'storeInject'])->name('ttx.exercises.injects.store');
            Route::get('/ttx/exercises/{exercise}/evaluate', [TenantTtxExerciseController::class, 'evaluateForm'])->name('ttx.exercises.evaluate');
            Route::post('/ttx/exercises/{exercise}/evaluate', [TenantTtxExerciseController::class, 'evaluateStore'])->name('ttx.exercises.evaluate.store');
            Route::post('/ttx/exercises/{exercise}/sessions', [TenantTtxSessionController::class, 'store'])->name('ttx.sessions.store');
            // TTX Session Preparation (P1): Tenant Admin sessions index + dedicated preparation page
            Route::get('/ttx/sessions', [TenantTtxSessionController::class, 'index'])->name('ttx.sessions.index');
            Route::get('/ttx/sessions/{session}/prepare', [TenantTtxSessionController::class, 'prepare'])->name('ttx.sessions.prepare');
            // Route Billing
            Route::get('/billing', [TenantBillingController::class, 'index'])->name('billing.index');
            Route::post('/billing/subscribe', [TenantBillingController::class, 'subscribe'])->name('billing.subscribe');
            Route::post('/billing/request', [TenantBillingController::class, 'requestPackageChange'])->name('billing.request');

            // Route Phishing Campaigns
            Route::get('/phishing', [TenantPhishingController::class, 'index'])->name('phishing.index');
            Route::get('/phishing/create', [TenantPhishingController::class, 'create'])->name('phishing.create');
            Route::post('/phishing', [TenantPhishingController::class, 'store'])->name('phishing.store');
            Route::get('/phishing/{campaign}', [TenantPhishingController::class, 'show'])->name('phishing.show');
            Route::post('/phishing/{campaign}/send', [TenantPhishingController::class, 'send'])->name('phishing.send');
        });

    Route::prefix('tenant')->name('tenant.')->group(function () {
        Route::post('/ttx/sessions/{session}/participants', [TenantTtxSessionController::class, 'assign'])->name('ttx.sessions.participants.store');
        Route::post('/ttx/sessions/{session}/facilitators', [TenantTtxSessionController::class, 'storeFacilitator'])->name('ttx.sessions.facilitators.store');
        Route::delete('/ttx/sessions/{session}/facilitators/{user}', [TenantTtxSessionController::class, 'removeFacilitator'])->whereNumber('user')->name('ttx.sessions.facilitators.destroy');
        Route::delete('/ttx/sessions/{session}/participants/{participant}', [TenantTtxSessionController::class, 'remove'])->whereNumber('participant')->name('ttx.sessions.participants.destroy');
        Route::post('/ttx/sessions/{session}/teams', [TenantTtxSessionController::class, 'storeTeam'])->name('ttx.sessions.teams.store');
        Route::delete('/ttx/sessions/{session}/teams/{team}', [TenantTtxSessionController::class, 'removeTeam'])->whereNumber('team')->name('ttx.sessions.teams.destroy');
        Route::put('/ttx/sessions/{session}/teams/{team}/responsibilities', [TenantTtxSessionController::class, 'updateTeamResponsibilities'])->whereNumber('team')->name('ttx.sessions.teams.responsibilities.update');
        Route::post('/ttx/sessions/{session}/responsibility-assignments', [TenantTtxSessionController::class, 'storeResponsibilityAssignment'])->name('ttx.sessions.responsibility-assignments.store');
        Route::put('/ttx/sessions/{session}/responsibility-assignments/{assignment}', [TenantTtxSessionController::class, 'updateResponsibilityAssignment'])->whereNumber('assignment')->name('ttx.sessions.responsibility-assignments.update');
        Route::delete('/ttx/sessions/{session}/responsibility-assignments/{assignment}', [TenantTtxSessionController::class, 'removeResponsibilityAssignment'])->whereNumber('assignment')->name('ttx.sessions.responsibility-assignments.destroy');
        Route::post('/ttx/sessions/{session}/ready', [TenantTtxSessionController::class, 'ready'])->name('ttx.sessions.ready');
        Route::post('/ttx/sessions/{session}/start', [TenantTtxSessionController::class, 'start'])->name('ttx.sessions.start');
        Route::post('/ttx/sessions/{session}/advance', [TenantTtxSessionController::class, 'advance'])->name('ttx.sessions.advance');
        Route::post('/ttx/sessions/{session}/pause', [TenantTtxSessionController::class, 'pause'])->name('ttx.sessions.pause');
        Route::post('/ttx/sessions/{session}/resume', [TenantTtxSessionController::class, 'resume'])->name('ttx.sessions.resume');
        Route::post('/ttx/sessions/{session}/cancel', [TenantTtxSessionController::class, 'cancel'])->name('ttx.sessions.cancel');
        Route::post('/ttx/sessions/{session}/responses', [TenantTtxSessionController::class, 'storeResponse'])->name('ttx.sessions.responses.store');
        Route::put('/ttx/sessions/{session}/responses/{response}', [TenantTtxSessionController::class, 'updateResponse'])->name('ttx.sessions.responses.update');
        Route::put('/ttx/sessions/{session}/evaluation', [TenantTtxSessionController::class, 'updateEvaluation'])->name('ttx.sessions.evaluation.update');
        Route::post('/ttx/sessions/{session}/action-items', [TenantTtxSessionController::class, 'storeActionItem'])->name('ttx.sessions.action-items.store');
        Route::put('/ttx/sessions/{session}/action-items/{actionItem}', [TenantTtxSessionController::class, 'updateActionItem'])->name('ttx.sessions.action-items.update');
        Route::put('/ttx/sessions/{session}/after-action-summary', [TenantTtxSessionController::class, 'updateAfterActionSummary'])->name('ttx.sessions.aar.update');
        Route::post('/ttx/sessions/{session}/complete', [TenantTtxSessionController::class, 'complete'])->name('ttx.sessions.complete');
    });

    Route::middleware('can:access-user-dashboard')
        ->prefix('me')
        ->name('user.')
        ->group(function () {

            Route::get('/dashboard', UserDashboardController::class)->name('dashboard');

            // Route Training
            Route::get('/training', [UserTrainingController::class, 'index'])->name('training.index');
            Route::get('/training/{assignment}', [UserTrainingController::class, 'show'])->name('training.show');
            Route::patch('/training/{assignment}/complete', [UserTrainingController::class, 'markComplete'])->name('training.complete');

            Route::get('/courses', [UserCourseLearningController::class, 'index'])->name('courses.index');
            Route::get('/certificates', [UserLearningEvidenceController::class, 'certificates'])->name('certificates.index');
            Route::get('/learning-history', [UserLearningEvidenceController::class, 'history'])->name('learning-history.index');
            Route::get('/learning-paths/{learningPathAssignment}', [UserLearningPathController::class, 'show'])->name('learning-paths.show');
            Route::get('/learning-paths/{learningPathAssignment}/continue', [UserLearningPathController::class, 'continue'])->name('learning-paths.continue');
            Route::get('/programs', [UserAwarenessProgramController::class, 'index'])->name('programs.index');
            Route::get('/programs/{awarenessProgram}', [UserAwarenessProgramController::class, 'show'])->name('programs.show');
            Route::get('/courses/{courseAssignment}', [UserCourseLearningController::class, 'show'])->name('courses.show');
            Route::get('/courses/{courseAssignment}/continue', [UserCourseLearningController::class, 'continue'])->name('courses.continue');
            Route::get('/courses/{courseAssignment}/certificate', [UserCourseLearningController::class, 'certificate'])->name('courses.certificate');
            Route::get('/courses/{courseAssignment}/items/{item}', [UserCourseLearningController::class, 'item'])->whereNumber('item')->name('courses.items.show');
            Route::post('/courses/{courseAssignment}/items/{item}/complete', [UserCourseLearningController::class, 'completeArticle'])->whereNumber('item')->name('courses.items.complete');
            Route::post('/courses/{courseAssignment}/items/{item}/video/session', [UserCourseLearningController::class, 'startVideoSession'])->whereNumber('item')->name('courses.items.video.session');
            Route::post('/courses/{courseAssignment}/items/{item}/video/events', [UserCourseLearningController::class, 'storeVideoEvent'])->whereNumber('item')->middleware('throttle:course-video-progress')->name('courses.items.video.events');
            if (app()->environment('e2e')) {
                Route::post('/courses/{courseAssignment}/items/{item}/video/e2e-complete', [UserCourseLearningController::class, 'completeVideoForE2e'])->whereNumber('item')->name('courses.items.video.e2e-complete');
            }
            Route::post('/courses/{courseAssignment}/items/{item}/quiz/start', [UserCourseQuizController::class, 'start'])->whereNumber('item')->name('courses.items.quiz.start');
            Route::get('/courses/{courseAssignment}/items/{item}/quiz/attempts/{attempt}', [UserCourseQuizController::class, 'attempt'])->whereNumber(['item', 'attempt'])->name('courses.items.quiz.attempt');
            Route::post('/courses/{courseAssignment}/items/{item}/quiz/attempts/{attempt}/submit', [UserCourseQuizController::class, 'submit'])->whereNumber(['item', 'attempt'])->name('courses.items.quiz.submit');
            Route::get('/courses/{courseAssignment}/items/{item}/quiz/attempts/{attempt}/review', [UserCourseQuizController::class, 'review'])->whereNumber(['item', 'attempt'])->name('courses.items.quiz.review');
            Route::get('/courses/{courseAssignment}/items/{item}/case-study', [UserCourseCaseStudyController::class, 'show'])->whereNumber('item')->name('courses.items.case-study.show');
            Route::post('/courses/{courseAssignment}/items/{item}/case-study/submit', [UserCourseCaseStudyController::class, 'submit'])->whereNumber('item')->name('courses.items.case-study.submit');
            Route::get('/courses/{courseAssignment}/items/{item}/case-study/review', [UserCourseCaseStudyController::class, 'review'])->whereNumber('item')->name('courses.items.case-study.review');

            // Route Quizzes for Users
            Route::get('/training/{assignment}/quiz', [UserQuizController::class, 'show'])->name('training.quiz');
            Route::post('/training/{assignment}/quiz/start', [UserQuizController::class, 'start'])->name('training.quiz.start');
            Route::get('/quiz/attempt/{attempt}', [UserQuizController::class, 'attempt'])->name('training.quiz.attempt');
            Route::post('/quiz/attempt/{attempt}/submit', [UserQuizController::class, 'submit'])->name('training.quiz.submit');
            Route::get('/quiz/attempt/{attempt}/review', [UserQuizController::class, 'review'])->name('training.quiz.review');
            Route::get('/quiz-result/{attempt}', [UserQuizController::class, 'result'])->name('quiz.result');
            Route::get('/score', [UserScoreController::class, 'index'])->name('score');

            // Assigned Tabletop sessions for learners and facilitators.
            Route::get('/tabletop', [UserTtxSessionController::class, 'index'])->name('ttx.index');

            // Route Cases for Users
            Route::get('/cases', [UserCaseController::class, 'index'])->name('cases.index');
            Route::post('/cases/{caseStudy}/start', [UserCaseController::class, 'start'])->name('cases.start');
            Route::get('/cases/run/{participation}', [UserCaseController::class, 'run'])->name('cases.run');
            Route::post('/cases/run/{participation}', [UserCaseController::class, 'submit'])->name('cases.submit');
            Route::get('/cases/result/{participation}', [UserCaseController::class, 'result'])->name('cases.result');

            // Route CTF for Users
            Route::get('/ctf', [UserCtfController::class, 'index'])->name('ctf.index');
            Route::get('/ctf/leaderboard', UserCtfLeaderboardController::class)->name('ctf.leaderboard');
            Route::get('/ctf/events', [UserCtfEventController::class, 'index'])->name('ctf.events.index');
            Route::get('/ctf/events/{event}/leaderboard', CtfEventLeaderboardController::class)
                ->whereNumber('event')
                ->name('ctf.events.leaderboard');
            Route::get('/ctf/events/{event}', [UserCtfEventController::class, 'show'])
                ->whereNumber('event')
                ->name('ctf.events.show');
            Route::get('/ctf/events/{event}/challenges/{eventChallenge}', [UserCtfEventController::class, 'challenge'])
                ->whereNumber(['event', 'eventChallenge'])
                ->name('ctf.events.challenges.show');
            Route::post('/ctf/events/{event}/challenges/{eventChallenge}/submit', [UserCtfEventController::class, 'submit'])
                ->whereNumber(['event', 'eventChallenge'])
                ->name('ctf.events.challenges.submit');
            Route::get('/ctf/{challenge}', [UserCtfController::class, 'show'])->whereNumber('challenge')->name('ctf.show');
            Route::post('/ctf/{challenge}/hints/{hint}/reveal', [UserCtfController::class, 'revealHint'])
                ->whereNumber('challenge')
                ->whereNumber('hint')
                ->name('ctf.hints.reveal');
            Route::post('/ctf/{challenge}/submit', [UserCtfController::class, 'submit'])
                ->whereNumber('challenge')
                ->name('ctf.submit');

            // Route Badges & Leaderboard
            Route::get('/badges', [BadgeController::class, 'index'])->name('badges.index');
            Route::get('/leaderboard', [LeaderboardController::class, 'index'])->name('leaderboard.index');
        });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/avatar', [ProfileController::class, 'uploadAvatar'])->name('profile.avatar');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
