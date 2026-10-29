<?php

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Models\ModuleAssignment;
use App\Models\QuizAttempt;
use App\Services\AssessmentLifecycle;
use App\Services\ExpiredTrialAccess;
use App\Services\LegacyLearningCompatibility;
use App\Services\TenantEntitlement;
use App\Services\UserAccessManager;
use App\Support\Audit\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class MyTrainingController extends Controller
{
    public function index(Request $request)
    {
        $userId = $request->user()->id;
        $tenant = $request->user()->tenant;

        if (! $tenant) {
            abort(403, 'Anda tidak terikat pada organisasi.');
        }

        $expired = app(ExpiredTrialAccess::class)->expired($tenant);
        $entitledModuleIds = $expired ? [] : app(TenantEntitlement::class)->getEntitledModuleIds($tenant);
        $compatibility = app(LegacyLearningCompatibility::class);

        // User hanya bisa melihat assignment miliknya sendiri,
        // termasuk info apakah modulnya punya quiz aktif
        $assignments = ModuleAssignment::with([
            'module:id,title,description,duration_minutes',
            'module.quiz:id,training_module_id',
        ])
            ->where('user_id', $userId)
            ->tap(fn ($query) => $compatibility->constrainToPreCutover($query))
            ->where(function ($query) use ($entitledModuleIds) {
                $query->whereIn('status', ['completed', 'cancelled'])
                    ->orWhere(function ($active) use ($entitledModuleIds) {
                        $active->whereIn('status', ['assigned', 'in_progress'])
                            ->whereIn('training_module_id', $entitledModuleIds);
                    });
            })
            ->orderBy('created_at', 'desc')
            ->get();

        // Filter out modules revoked from this user
        $manager = app(UserAccessManager::class);
        $assignments = $assignments->filter(function ($assignment) use ($manager, $request) {
            if (in_array($assignment->status, ['completed', 'cancelled'], true)) {
                return true;
            }

            return $manager->hasModuleAccessById($request->user(), $assignment->training_module_id);
        })->values();

        return Inertia::render('User/MyTraining/Index', [
            'assignments' => $assignments,
        ]);
    }

    public function show(ModuleAssignment $assignment)
    {
        if ($assignment->user_id !== auth()->id()) {
            abort(403, 'Anda tidak berhak melihat assignment ini.');
        }

        $compatibility = app(LegacyLearningCompatibility::class);
        $compatibility->assertReadable($assignment);
        $historical = $compatibility->isHistorical($assignment);

        if (! $historical && $redirect = app(ExpiredTrialAccess::class)->redirectBlockedGet(request())) {
            return $redirect;
        }

        $tenant = auth()->user()->tenant;
        $entitlement = app(TenantEntitlement::class);

        if (! $historical && (! $tenant || ! $entitlement->hasModule($tenant, $assignment->training_module_id))) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Modul Tidak Tersedia',
                'message' => 'Organisasi Anda belum mengaktifkan modul ini.',
                'cta' => 'Hubungi admin organisasi',
            ])->toResponse(request())->setStatusCode(403);
        }

        if (! $historical && ! app(UserAccessManager::class)->hasModuleAccessById(auth()->user(), $assignment->training_module_id)) {
            return Inertia::render('Shared/FeatureLocked', [
                'title' => 'Akses Modul Dibatasi',
                'message' => 'Admin telah membatasi akses Anda ke modul ini.',
                'cta' => 'Hubungi admin organisasi',
            ])->toResponse(request())->setStatusCode(403);
        }

        $assignment->load(['module.pretestQuiz', 'module.posttestQuiz']);
        $module = $assignment->module;
        $lifecycle = app(AssessmentLifecycle::class)->state($assignment);
        $pretestAttempt = $lifecycle['pretest_attempt'];
        $posttestAttempt = $lifecycle['posttest_attempt'];
        $pretestQuiz = $lifecycle['pretest_quiz'];
        $posttestQuiz = $lifecycle['posttest_quiz'];

        $modulePayload = [
            'id' => $module->id,
            'title' => $module->title,
            'description' => $module->description,
            'duration_minutes' => $module->duration_minutes,
        ];

        if (app(AssessmentLifecycle::class)->canAccessContent($assignment)) {
            $modulePayload['content_html'] = $module->content_html;
        }

        return Inertia::render('User/MyTraining/Show', [
            'assignment' => $assignment,
            'module' => $modulePayload,
            'lifecycle' => collect($lifecycle)->except(['pretest_attempt', 'posttest_attempt', 'pretest_quiz', 'posttest_quiz'])->all(),
            'pretestQuiz' => $pretestQuiz ? [
                'id' => $pretestQuiz->id,
                'title' => $pretestQuiz->title,
                'passing_score' => $pretestQuiz->passing_score,
            ] : null,
            'posttestQuiz' => $posttestQuiz ? [
                'id' => $posttestQuiz->id,
                'title' => $posttestQuiz->title,
                'passing_score' => $posttestQuiz->passing_score,
            ] : null,
            'pretestAttempt' => $pretestAttempt ? [
                'id' => $pretestAttempt->id,
                'score' => $pretestAttempt->score,
                'submitted_at' => $pretestAttempt->submitted_at?->toIso8601String(),
            ] : null,
            'posttestAttempt' => $posttestAttempt ? [
                'id' => $posttestAttempt->id,
                'score' => $posttestAttempt->score,
                'submitted_at' => $posttestAttempt->submitted_at?->toIso8601String(),
            ] : null,
            'compatibility' => [
                'read_only' => $historical,
                'cutover_at' => $compatibility->cutoverAt()->toIso8601String(),
            ],
        ]);
    }

    public function markComplete(Request $request, ModuleAssignment $assignment)
    {
        if ($assignment->user_id !== $request->user()->id) {
            abort(403, 'Anda tidak berhak mengubah assignment ini.');
        }

        app(LegacyLearningCompatibility::class)->assertMutable($assignment);

        app(ExpiredTrialAccess::class)->denyMutation($request);

        $user = $request->user();
        abort_if($assignment->status === 'cancelled', 422, 'Assignment sudah dibatalkan.');
        abort_unless($user->tenant && app(TenantEntitlement::class)->hasModule($user->tenant, $assignment->training_module_id), 403, 'Organisasi Anda belum mengaktifkan modul ini.');
        abort_unless(app(UserAccessManager::class)->hasModuleAccessById($user, $assignment->training_module_id), 403, 'Akses modul dibatasi oleh admin.');

        $module = $assignment->module;
        abort_if($module->posttest_quiz_id !== null, 403, 'Selesaikan posttest untuk menyelesaikan modul ini.');
        if ($module->pretest_quiz_id) {
            abort_unless(QuizAttempt::where('quiz_id', $module->pretest_quiz_id)
                ->where('user_id', $user->id)
                ->where('status', 'submitted')
                ->exists(), 403, 'Selesaikan pretest terlebih dahulu.');
        }

        if ($assignment->status === 'completed') {
            return redirect()->back();
        }

        DB::transaction(function () use ($assignment) {
            $assignment->update([
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            Audit::log('training.completed', $assignment, [
                'module_id' => $assignment->training_module_id,
            ]);
        });

        return redirect()->route('user.training.index');
    }
}
