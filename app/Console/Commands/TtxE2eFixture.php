<?php

namespace App\Console\Commands;

use App\Enums\TtxSessionInjectStatus;
use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxAfterActionSummary;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxPlaybook;
use App\Models\TtxScore;
use App\Models\TtxSessionEvaluation;
use App\Models\TtxTeam;
use App\Models\TtxTeamMember;
use App\Models\User;
use App\Services\TtxSessionService;
use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class TtxE2eFixture extends Command
{
    protected $signature = 'ttx:e2e-fixture';

    protected $description = 'Create deterministic E2E fixture data for Playwright facilitator console tests';

    public function handle(DestructiveDatabaseGuard $databaseGuard): int
    {
        try {
            $databaseGuard->assertApproved('awareness_e2e');
        } catch (DatabaseSafetyException $exception) {
            $this->error("SAFETY REFUSAL: {$exception->getMessage()}");

            return static::FAILURE;
        }

        // ── SAFETY GUARD ──────────────────────────────────────────
        $env = app()->environment();
        $dbName = config('database.connections.'.config('database.default').'.database');

        if (! in_array($env, ['e2e', 'testing'])) {
            $this->error("❌ SAFETY REFUSAL: APP_ENV='{$env}' is not 'e2e' or 'testing'.");
            $this->error('   This command must only run against the awareness_e2e database.');

            return static::FAILURE;
        }

        if ($dbName !== 'awareness_e2e') {
            $this->error("❌ SAFETY REFUSAL: DB_DATABASE='{$dbName}' is not 'awareness_e2e'.");
            $this->error('   This command must only run against the awareness_e2e database.');

            return static::FAILURE;
        }

        $this->info("✅ Safety guard passed: env={$env}, db={$dbName}");

        // Schema lifecycle and deterministic fixture provisioning must run as
        // the owner. The browser server keeps using awareness_app so RLS is
        // exercised under the real runtime boundary instead of table-owner
        // bypass semantics.
        DB::setDefaultConnection('pgsql_owner');

        // ── MIGRATE FRESH ─────────────────────────────────────────
        // awareness_e2e must already exist with correct privileges.
        // If the database or user permissions are missing, Artisan will fail here.
        $this->info('Running migrate:fresh on awareness_e2e...');
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->info(Artisan::output());

        // ── BASE SEEDERS ──────────────────────────────────────────
        // DatabaseSeeder intentionally creates reference data only in e2e. Browser
        // identities are provisioned explicitly below so seed safety remains closed.
        $this->info('Seeding base data...');
        Artisan::call('db:seed', ['--force' => true]);
        $this->info(Artisan::output());

        User::create([
            'name' => 'Super Admin',
            'email' => 'superadmin@platform.local',
            'password' => 'password',
            'role' => UserRole::SuperAdmin,
            'tenant_id' => null,
            'is_active' => true,
        ]);
        $compatibilityTenant = Tenant::create([
            'name' => 'Acme Corporation',
            'slug' => 'acme',
            'status' => 'active',
        ]);
        $compatibilityTenant->forceFill(['onboarding_completed_at' => now()])->save();
        Subscription::create([
            'tenant_id' => $compatibilityTenant->id,
            'package_id' => Package::where('slug', 'pro')->sole()->id,
            'kind' => 'standard',
            'status' => 'active',
            'started_at' => now(),
        ]);
        User::create([
            'name' => 'Admin Acme',
            'email' => 'admin@acme.local',
            'password' => 'password',
            'role' => UserRole::TenantAdmin,
            'tenant_id' => $compatibilityTenant->id,
            'is_active' => true,
        ]);
        User::create([
            'name' => 'Budi Santoso',
            'email' => 'budi@acme.local',
            'password' => 'password',
            'role' => UserRole::User,
            'tenant_id' => $compatibilityTenant->id,
            'is_active' => true,
        ]);

        $trialPackage = Package::where('slug', 'trial')->sole();
        foreach ([
            ['slug' => 'trial-onboarding', 'email' => 'trial-onboarding@e2e.local', 'completed' => false, 'ends_at' => now()->addDays(14)],
            ['slug' => 'trial-onboarding-mobile', 'email' => 'trial-onboarding-mobile@e2e.local', 'completed' => false, 'ends_at' => now()->addDays(14)],
            ['slug' => 'trial-active', 'email' => 'trial-active@e2e.local', 'completed' => true, 'ends_at' => now()->addDays(6)],
            ['slug' => 'trial-active-mobile', 'email' => 'trial-active-mobile@e2e.local', 'completed' => true, 'ends_at' => now()->addDays(6)],
            ['slug' => 'trial-expired', 'email' => 'trial-expired@e2e.local', 'completed' => true, 'ends_at' => now()->subMinute()],
        ] as $fixture) {
            $trialTenant = Tenant::create([
                'name' => $fixture['completed'] ? 'E2E Trial Organization' : 'SecurAware Workspace',
                'slug' => $fixture['slug'],
                'status' => 'active',
            ]);
            if ($fixture['completed']) {
                $trialTenant->forceFill(['onboarding_completed_at' => now()])->save();
            }

            $trialAdmin = User::create([
                'name' => 'E2E Trial Admin',
                'email' => $fixture['email'],
                'password' => 'password',
                'role' => UserRole::TenantAdmin,
                'tenant_id' => $trialTenant->id,
                'is_active' => true,
            ]);
            $trialAdmin->forceFill(['email_verified_at' => now()])->save();

            Subscription::create([
                'tenant_id' => $trialTenant->id,
                'package_id' => $trialPackage->id,
                'kind' => 'trial',
                'status' => 'active',
                'started_at' => now()->subDays(8),
                'ends_at' => $fixture['ends_at'],
            ]);
        }
        $this->info('Trial lifecycle browser fixtures created.');

        // ── E2E TENANT ────────────────────────────────────────────
        $tenant = Tenant::create([
            'name' => 'E2E Test Tenant',
            'slug' => 'e2e',
            'status' => 'active',
        ]);
        $tenant->forceFill(['onboarding_completed_at' => now()])->save();
        Subscription::create([
            'tenant_id' => $tenant->id,
            'package_id' => Package::where('slug', 'pro')->sole()->id,
            'kind' => 'standard',
            'status' => 'active',
            'started_at' => now(),
        ]);
        $this->info("E2E tenant created: id={$tenant->id}");

        // ── E2E USERS ─────────────────────────────────────────────
        // The session creator is the Tenant Admin facilitator.
        $facilitator = User::create([
            'name' => 'E2E Facilitator',
            'email' => 'facilitator@e2e.local',
            'password' => 'password',
            'role' => UserRole::TenantAdmin,
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $this->info("Facilitator created: id={$facilitator->id}");

        // A second admin remains available for authorization checks.
        $admin = User::create([
            'name' => 'E2E Admin',
            'email' => 'admin@e2e.local',
            'password' => 'password',
            'role' => UserRole::TenantAdmin,
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $this->info("Admin created: id={$admin->id}");

        $unmappedAdmin = User::create([
            'name' => 'E2E Unmapped Admin',
            'email' => 'unmapped-admin@e2e.local',
            'password' => 'password',
            'role' => UserRole::TenantAdmin,
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);

        // Participant user (for conflict/dirty sessions)
        $participant = User::create([
            'name' => 'E2E Participant',
            'email' => 'participant@e2e.local',
            'password' => 'password',
            'role' => UserRole::User,
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);
        $this->info("Participant created: id={$participant->id}");

        $unrelatedLearner = User::create([
            'name' => 'E2E Unrelated Learner',
            'email' => 'unrelated@e2e.local',
            'password' => 'password',
            'role' => UserRole::User,
            'tenant_id' => $tenant->id,
            'is_active' => true,
        ]);

        $foreignTenant = Tenant::create([
            'name' => 'E2E Foreign Tenant',
            'slug' => 'e2e-foreign',
            'status' => 'active',
        ]);
        $foreignTenant->forceFill(['onboarding_completed_at' => now()])->save();
        Subscription::create([
            'tenant_id' => $foreignTenant->id,
            'package_id' => Package::where('slug', 'pro')->sole()->id,
            'kind' => 'standard',
            'status' => 'active',
            'started_at' => now(),
        ]);
        $foreignUser = User::create([
            'name' => 'E2E Foreign Learner',
            'email' => 'foreign@e2e.local',
            'password' => 'password',
            'role' => UserRole::User,
            'tenant_id' => $foreignTenant->id,
            'is_active' => true,
        ]);
        $foreignAdmin = User::create([
            'name' => 'E2E Foreign Admin',
            'email' => 'foreign-admin@e2e.local',
            'password' => 'password',
            'role' => UserRole::TenantAdmin,
            'tenant_id' => $foreignTenant->id,
            'is_active' => true,
        ]);

        // Dedicated pre-session prerequisite matrix. Each actor owns an isolated
        // tenant so browser recovery checks never depend on another spec's data.
        $prerequisiteActors = [];
        foreach ([
            'no-exercise' => ['exercise' => false, 'playbook' => true],
            'no-playbook' => ['exercise' => true, 'playbook' => false],
            'neither' => ['exercise' => false, 'playbook' => false],
            'ready' => ['exercise' => true, 'playbook' => true],
            'closure-desktop' => ['exercise' => false, 'playbook' => false],
            'closure-mobile' => ['exercise' => false, 'playbook' => false],
        ] as $state => $prerequisites) {
            $prerequisiteTenant = Tenant::create([
                'name' => 'E2E TTX Prerequisite '.str($state)->headline(),
                'slug' => 'e2e-ttx-'.$state,
                'status' => 'active',
            ]);
            $prerequisiteTenant->forceFill(['onboarding_completed_at' => now()])->save();
            Subscription::create([
                'tenant_id' => $prerequisiteTenant->id,
                'package_id' => Package::where('slug', 'pro')->sole()->id,
                'kind' => 'standard',
                'status' => 'active',
                'started_at' => now(),
            ]);
            $prerequisiteAdmin = User::create([
                'name' => 'E2E TTX '.str($state)->headline(),
                'email' => "ttx-{$state}@e2e.local",
                'password' => 'password',
                'role' => UserRole::TenantAdmin,
                'tenant_id' => $prerequisiteTenant->id,
                'is_active' => true,
            ]);
            $prerequisiteActors[$state] = $prerequisiteAdmin->email;

            if ($prerequisites['playbook']) {
                TtxPlaybook::create([
                    'tenant_id' => $prerequisiteTenant->id,
                    'title' => 'E2E Prerequisite Playbook',
                    'content' => 'Validate, contain, and coordinate the response.',
                    'is_active' => true,
                ]);
            }

            if ($prerequisites['exercise']) {
                $prerequisiteExercise = TtxExercise::create([
                    'tenant_id' => $prerequisiteTenant->id,
                    'title' => 'E2E Prerequisite Exercise',
                    'scenario' => 'A deterministic prerequisite exercise.',
                    'phase' => 'planning',
                ]);
                TtxInject::create([
                    'tenant_id' => $prerequisiteTenant->id,
                    'exercise_id' => $prerequisiteExercise->id,
                    'order' => 1,
                    'title' => 'Initial prerequisite inject',
                    'description' => 'A usable Exercise requires at least one inject.',
                ]);
            }
        }

        // ── EXERCISE + INJECTS ────────────────────────────────────
        $playbook = TtxPlaybook::create([
            'tenant_id' => $tenant->id,
            'title' => 'E2E Response Playbook',
            'content' => 'Validate the incident and coordinate the response.',
            'is_active' => true,
        ]);
        $exercise = TtxExercise::create([
            'tenant_id' => $tenant->id,
            'title' => 'E2E Phishing Response',
            'scenario' => 'Simulated phishing attack targeting the organization.',
            'objectives' => 'Test incident response coordination.',
            'scope' => 'Organization-wide.',
            'playbook_id' => $playbook->id,
            'phase' => 'planning',
        ]);

        $injects = collect();
        foreach ([1, 2, 3] as $order) {
            $injects->push(TtxInject::create([
                'tenant_id' => $tenant->id,
                'exercise_id' => $exercise->id,
                'order' => $order,
                'title' => "Inject {$order}: Scenario Update",
                'description' => "Inject {$order} description for E2E testing.",
            ]));
        }
        $this->info('Exercise + 3 injects created');

        // ── SERVICE INSTANCE ──────────────────────────────────────
        $service = app(TtxSessionService::class);

        // ── SESSION A: READY ──────────────────────────────────────
        $readySession = $service->create($facilitator, $exercise, 'E2E Ready Session');
        $readyTeam = $service->createTeam($facilitator, $readySession, 'Security');
        $service->updateTeamResponsibilities($facilitator, $readySession, $readyTeam->id, 'Coordinate the security response.');
        $service->assignParticipant($facilitator, $readySession, $participant, $readyTeam);
        $readySession = $service->markReady($facilitator, $readySession);
        $this->info("Ready session created: id={$readySession->id}");

        // ── SESSION B: CONFLICT ───────────────────────────────────
        // State: in_progress, 1 active inject with an official response (revision 1)
        // Used by two browser contexts to produce a stale-revision 409.
        $conflictSession = $service->create($facilitator, $exercise, 'E2E Conflict Session');
        $conflictTeam = $service->createTeam($facilitator, $conflictSession, 'Security');
        $service->updateTeamResponsibilities($facilitator, $conflictSession, $conflictTeam->id, 'Coordinate the security response.');
        $service->assignParticipant($facilitator, $conflictSession, $participant, $conflictTeam);
        $conflictSession = $service->markReady($facilitator, $conflictSession);
        // Only the creator Tenant Admin starts the session.
        $conflictSession = $service->start($facilitator, $conflictSession);

        $conflictActiveInject = $conflictSession->injects()
            ->where('status', TtxSessionInjectStatus::Active)
            ->first();

        $service->storeResponse($participant, $conflictSession, $conflictActiveInject->id, [
            'decision' => 'Contain the phishing email immediately.',
            'rationale' => 'Quick containment limits exposure.',
            'owner' => 'Security Team',
            'immediate_actions' => 'Block sender domain, notify users.',
            'coordination_handoff' => 'Security coordinates with IT operations.',
            'escalation' => 'CISO',
            'unknowns' => 'Number of affected users.',
            'notes' => 'Initial response for E2E conflict test.',
        ]);
        $this->info("Conflict session created: id={$conflictSession->id}, inject={$conflictActiveInject->id}");

        // ── SESSION C: DIRTY ──────────────────────────────────────
        // State: in_progress, 1 locked inject (with response) + 1 active inject
        // Used to test dirty-state tracking when switching between injects.
        $dirtySession = $service->create($facilitator, $exercise, 'E2E Dirty Session');
        $dirtyTeam = $service->createTeam($facilitator, $dirtySession, 'Security');
        $service->updateTeamResponsibilities($facilitator, $dirtySession, $dirtyTeam->id, 'Coordinate the security response.');
        $service->assignParticipant($facilitator, $dirtySession, $participant, $dirtyTeam);
        $dirtySession = $service->markReady($facilitator, $dirtySession);
        // Only the creator Tenant Admin starts the session.
        $dirtySession = $service->start($facilitator, $dirtySession);

        // First inject is active — create a response
        $dirtyFirstInject = $dirtySession->injects()
            ->where('status', TtxSessionInjectStatus::Active)
            ->first();

        $service->storeResponse($participant, $dirtySession, $dirtyFirstInject->id, [
            'decision' => 'Escalate to management immediately.',
            'rationale' => 'Severity warrants escalation.',
            'owner' => 'Management',
            'immediate_actions' => 'Brief CISO and legal.',
            'coordination_handoff' => 'Security coordinates with management.',
            'escalation' => 'Board',
            'unknowns' => 'Full scope of breach.',
            'notes' => 'Initial response for E2E dirty form test.',
        ]);

        // Advance to next inject (locks first inject + response, activates second)
        $service->advanceInject($dirtySession, $facilitator);

        $dirtySession->refresh();
        $dirtyActiveInject = $dirtySession->injects()
            ->where('status', TtxSessionInjectStatus::Active)
            ->first();

        $this->info("Dirty session created: id={$dirtySession->id}, locked={$dirtyFirstInject->id}, active={$dirtyActiveInject->id}");

        // Dedicated pause/resume flow, independent from progression fixtures.
        $pauseSession = $service->create($facilitator, $exercise, 'E2E Pause Resume Session');
        $pauseTeam = $service->createTeam($facilitator, $pauseSession, 'Pause Response Team');
        $service->updateTeamResponsibilities($facilitator, $pauseSession, $pauseTeam->id, 'Preserve evidence through an operational pause.');
        $service->assignParticipant($facilitator, $pauseSession, $participant, $pauseTeam);
        $pauseSession = $service->markReady($facilitator, $pauseSession);
        $pauseSession = $service->start($facilitator, $pauseSession);
        $pauseActiveInject = $pauseSession->injects()->where('status', TtxSessionInjectStatus::Active)->firstOrFail();
        $service->storeResponse($participant, $pauseSession, $pauseActiveInject->id, [
            'decision' => 'Pertahankan bukti pause resume.',
            'rationale' => 'Jeda operasional tidak boleh mengubah bukti.',
            'owner' => 'Security',
            'immediate_actions' => 'Tunggu arahan fasilitator.',
            'coordination_handoff' => 'Security berkoordinasi dengan fasilitator.',
        ]);
        $this->info("Pause session created: id={$pauseSession->id}, active={$pauseActiveInject->id}");

        // Dedicated TTX-4D recovery fixtures. Each scenario owns its Session so
        // concurrent browser actors never depend on mutations from another spec.
        $recoverySession = $service->create($facilitator, $exercise, 'E2E Runtime Recovery');
        $service->addCoFacilitator($facilitator, $recoverySession, $admin->id);
        $recoveryTeam = $service->createTeam($facilitator, $recoverySession, 'Recovery Team');
        $service->updateTeamResponsibilities($facilitator, $recoverySession, $recoveryTeam->id, 'Reconcile facilitator runtime state.');
        $service->assignParticipant($facilitator, $recoverySession, $participant, $recoveryTeam);
        $recoverySession = $service->start($facilitator, $service->markReady($facilitator, $recoverySession));
        $recoveryActiveInject = $recoverySession->injects()->where('status', TtxSessionInjectStatus::Active)->firstOrFail();
        $service->storeResponse($participant, $recoverySession, $recoveryActiveInject->id, [
            'decision' => 'Advance only the inject observed by the facilitator.',
            'rationale' => 'An old command must not advance the next inject.',
            'immediate_actions' => 'Reconcile after a conflict.',
            'coordination_handoff' => 'Creator and co-facilitator compare state.',
        ]);

        $recoveryPauseSession = $service->create($facilitator, $exercise, 'E2E Pause Recovery');
        $service->addCoFacilitator($facilitator, $recoveryPauseSession, $admin->id);
        $recoveryPauseTeam = $service->createTeam($facilitator, $recoveryPauseSession, 'Pause Recovery Team');
        $service->updateTeamResponsibilities($facilitator, $recoveryPauseSession, $recoveryPauseTeam->id, 'Recover stale pause and resume commands.');
        $service->assignParticipant($facilitator, $recoveryPauseSession, $participant, $recoveryPauseTeam);
        $recoveryPauseSession = $service->start($facilitator, $service->markReady($facilitator, $recoveryPauseSession));

        $recoveryUnknownSession = $service->create($facilitator, $exercise, 'E2E Unknown Outcome Recovery');
        $recoveryUnknownTeam = $service->createTeam($facilitator, $recoveryUnknownSession, 'Unknown Outcome Team');
        $service->updateTeamResponsibilities($facilitator, $recoveryUnknownSession, $recoveryUnknownTeam->id, 'Reconcile an interrupted command.');
        $service->assignParticipant($facilitator, $recoveryUnknownSession, $participant, $recoveryUnknownTeam);
        $recoveryUnknownSession = $service->start($facilitator, $service->markReady($facilitator, $recoveryUnknownSession));

        $recoveryGateSession = $service->create($facilitator, $exercise, 'E2E Command Gate Recovery');
        $recoveryGateTeam = $service->createTeam($facilitator, $recoveryGateSession, 'Command Gate Team');
        $service->updateTeamResponsibilities($facilitator, $recoveryGateSession, $recoveryGateTeam->id, 'Block cross-command submission.');
        $service->assignParticipant($facilitator, $recoveryGateSession, $participant, $recoveryGateTeam);
        $recoveryGateSession = $service->start($facilitator, $service->markReady($facilitator, $recoveryGateSession));

        $recoveryPreparationSession = $service->create($facilitator, $exercise, 'E2E Preparation Recovery');
        $service->addCoFacilitator($facilitator, $recoveryPreparationSession, $admin->id);
        $recoveryPreparationTeam = $service->createTeam($facilitator, $recoveryPreparationSession, 'Preparation Recovery Team');
        $service->updateTeamResponsibilities($facilitator, $recoveryPreparationSession, $recoveryPreparationTeam->id, 'Preserve this server baseline.');

        $recoveryDebriefSession = $service->create($facilitator, $exercise, 'E2E Debrief Recovery');
        $service->addCoFacilitator($facilitator, $recoveryDebriefSession, $admin->id);
        $recoveryDebriefTeam = $service->createTeam($facilitator, $recoveryDebriefSession, 'Debrief Recovery Team');
        $service->updateTeamResponsibilities($facilitator, $recoveryDebriefSession, $recoveryDebriefTeam->id, 'Protect unsaved debrief drafts.');
        $recoveryDebriefSession->forceFill([
            'status' => 'debrief',
            'started_at' => now()->subHour(),
            'debrief_started_at' => now()->subMinutes(10),
        ])->save();

        $recoveryCompleteSession = $service->create($facilitator, $exercise, 'E2E Completion Recovery');
        $service->addCoFacilitator($facilitator, $recoveryCompleteSession, $admin->id);
        $recoveryCompleteSession->forceFill([
            'status' => 'debrief',
            'started_at' => now()->subHour(),
            'debrief_started_at' => now()->subMinutes(10),
        ])->save();
        foreach (array_keys(TtxSessionService::EVALUATION_DIMENSIONS) as $dimension) {
            TtxSessionEvaluation::forceCreate([
                'tenant_id' => $tenant->id,
                'session_id' => $recoveryCompleteSession->id,
                'dimension' => $dimension,
                'rating' => 'effective',
                'evidence' => "Recovery evidence {$dimension}",
                'finding' => "Recovery finding {$dimension}",
                'updated_by' => $facilitator->id,
            ]);
        }
        TtxAfterActionSummary::forceCreate([
            'tenant_id' => $tenant->id,
            'session_id' => $recoveryCompleteSession->id,
            'overall_summary' => 'Completion recovery summary.',
            'strengths' => 'Authoritative completion.',
            'improvement_areas' => 'Reconcile stale clients.',
            'key_lessons' => 'Never replay terminal commands.',
            'updated_by' => $facilitator->id,
        ]);

        // Dedicated cancellation fixtures; never reuse progression/security fixtures.
        $cancelSession = $service->create($facilitator, $exercise, 'E2E Cancellation In Progress');
        $cancelTeam = $service->createTeam($facilitator, $cancelSession, 'Cancellation Team');
        $service->updateTeamResponsibilities($facilitator, $cancelSession, $cancelTeam->id, 'Preserve cancellation evidence.');
        $service->assignParticipant($facilitator, $cancelSession, $participant, $cancelTeam);
        $cancelSession = $service->start($facilitator, $service->markReady($facilitator, $cancelSession));
        $cancelActiveInject = $cancelSession->injects()->where('status', TtxSessionInjectStatus::Active)->firstOrFail();
        $service->storeResponse($participant, $cancelSession, $cancelActiveInject->id, [
            'decision' => 'Preserve the cancellation response.',
            'rationale' => 'Historical evidence remains readable.',
            'immediate_actions' => 'Stop operational progression.',
            'coordination_handoff' => 'Notify the facilitator.',
        ]);

        $cancelPausedSession = $service->create($facilitator, $exercise, 'E2E Cancellation Paused');
        $cancelPausedTeam = $service->createTeam($facilitator, $cancelPausedSession, 'Paused Cancellation Team');
        $service->updateTeamResponsibilities($facilitator, $cancelPausedSession, $cancelPausedTeam->id, 'Pause before cancellation.');
        $service->assignParticipant($facilitator, $cancelPausedSession, $participant, $cancelPausedTeam);
        $cancelPausedSession = $service->start($facilitator, $service->markReady($facilitator, $cancelPausedSession));
        $cancelPausedSession = $service->pause($facilitator, $cancelPausedSession, 'E2E pause');

        $cancelDebriefSession = $service->create($facilitator, $exercise, 'E2E Cancellation Debrief');
        $cancelDebriefTeam = $service->createTeam($facilitator, $cancelDebriefSession, 'Debrief Cancellation Team');
        $service->updateTeamResponsibilities($facilitator, $cancelDebriefSession, $cancelDebriefTeam->id, 'Debrief before cancellation.');
        $service->assignParticipant($facilitator, $cancelDebriefSession, $participant, $cancelDebriefTeam);
        $cancelDebriefSession->forceFill([
            'status' => 'debrief',
            'started_at' => now()->subHour(),
            'debrief_started_at' => now()->subMinutes(15),
        ])->save();

        // ── SESSION D: HISTORICAL DIRTY RICH CONTENT ─────────────
        // Bypass model mutators deliberately to reproduce historical content
        // written before the TTX-specific sanitizer existed.
        $securitySession = $service->create($facilitator, $exercise, 'E2E Security Boundary Session');
        $securityTeam = $service->createTeam($facilitator, $securitySession, 'Security Boundary');
        $service->updateTeamResponsibilities($facilitator, $securitySession, $securityTeam->id, 'Validate safe runtime rendering.');
        $service->assignParticipant($facilitator, $securitySession, $participant, $securityTeam);
        $securitySession = $service->markReady($facilitator, $securitySession);
        $securitySession = $service->start($facilitator, $securitySession);
        $securityInject = $securitySession->injects()->where('status', TtxSessionInjectStatus::Active)->firstOrFail();
        $securitySnapshot = $securityInject->inject_snapshot;
        $securitySnapshot['description'] = '<h3>Konten historis TTX-1</h3><p>Markup <strong>aman</strong> tetap tampil.</p>'.
            '<img src=x onerror="window.__ttxXssExecuted=true"><script>window.__ttxXssExecuted=true</script>'.
            '<a href="javascript:window.__ttxXssExecuted=true">tautan berbahaya</a>';
        DB::table('ttx_session_injects')->where('id', $securityInject->id)->update([
            'inject_snapshot' => json_encode($securitySnapshot, JSON_THROW_ON_ERROR),
        ]);
        $this->info("Security boundary session created: id={$securitySession->id}, inject={$securityInject->id}");

        // ── SESSION E: COMPLETED HISTORY ──────────────────────────
        // This is intentionally finalized inside the gated fixture so browser
        // checks exercise historical authorization without mutating production.
        $completedSession = $service->create($facilitator, $exercise, 'E2E Completed History');
        $service->addCoFacilitator($facilitator, $completedSession, $admin->id);
        $completedTeam = $service->createTeam($facilitator, $completedSession, 'Historical Response Team');
        $service->updateTeamResponsibilities($facilitator, $completedSession, $completedTeam->id, 'Preserve participant-safe historical evidence.');
        $service->assignParticipant($facilitator, $completedSession, $participant, $completedTeam);
        $completedSession->forceFill([
            'status' => 'completed',
            'started_at' => now()->subHours(2),
            'debrief_started_at' => now()->subHour(),
            'completed_at' => now(),
        ])->save();
        TtxAfterActionSummary::forceCreate([
            'tenant_id' => $tenant->id,
            'session_id' => $completedSession->id,
            'overall_summary' => 'Tim menyelesaikan exercise dan mempertahankan koordinasi yang aman.',
            'strengths' => 'Eskalasi dan komunikasi berjalan konsisten.',
            'improvement_areas' => 'Dokumentasi keputusan perlu dipercepat.',
            'key_lessons' => 'Gunakan jalur eskalasi yang telah disepakati.',
            'updated_by' => $facilitator->id,
        ]);
        TtxSessionEvaluation::forceCreate([
            'tenant_id' => $tenant->id,
            'session_id' => $completedSession->id,
            'dimension' => 'detection_triage',
            'rating' => 'effective',
            'evidence' => 'E2E PRIVATE FACILITATOR EVIDENCE',
            'finding' => 'Temuan internal hanya untuk fasilitator.',
            'updated_by' => $facilitator->id,
        ]);
        $this->info("Completed history session created: id={$completedSession->id}");

        $cancelledHistorySession = $service->create($facilitator, $exercise, 'E2E Cancelled History');
        $service->addCoFacilitator($facilitator, $cancelledHistorySession, $admin->id);
        $cancelledHistorySession = $service->cancel($facilitator, $cancelledHistorySession, 'Historical cancellation fixture.');

        $removedHistorySession = $service->create($facilitator, $exercise, 'E2E Removed Facilitator History');
        $service->addCoFacilitator($facilitator, $removedHistorySession, $unmappedAdmin->id);
        $service->removeCoFacilitator($facilitator, $removedHistorySession, $unmappedAdmin->id);
        $removedHistorySession->forceFill([
            'status' => 'completed',
            'started_at' => now()->subHours(2),
            'debrief_started_at' => now()->subHour(),
            'completed_at' => now(),
        ])->save();

        // ── LEGACY READ-ONLY HISTORY ─────────────────────────────
        $legacyExercise = TtxExercise::create([
            'tenant_id' => $tenant->id,
            'title' => 'E2E Historical Legacy Exercise',
            'scenario' => 'Riwayat exercise sebelum runtime Sessions menjadi kanonis.',
            'objectives' => 'Mempertahankan bukti historis tanpa membuka mutasi runtime lama.',
            'scope' => 'Historical compatibility',
            'phase' => 'completed',
            'aar_notes' => 'Koordinasi historis terdokumentasi.',
            'corrective_actions' => ['Perbarui jalur eskalasi historis.'],
        ]);
        $legacyTeam = TtxTeam::create([
            'tenant_id' => $tenant->id,
            'exercise_id' => $legacyExercise->id,
            'name' => 'Tim Historis',
        ]);
        TtxTeamMember::create([
            'tenant_id' => $tenant->id,
            'team_id' => $legacyTeam->id,
            'user_id' => $participant->id,
            'role_in_team' => 'member',
        ]);
        TtxScore::create([
            'tenant_id' => $tenant->id,
            'exercise_id' => $legacyExercise->id,
            'user_id' => $participant->id,
            'score' => 88,
        ]);

        // ── WRITE METADATA ────────────────────────────────────────
        $metadataPath = base_path('tests/e2e/.fixtures/ttx.json');
        $metadataDir = dirname($metadataPath);

        if (! is_dir($metadataDir)) {
            mkdir($metadataDir, 0755, true);
        }

        $metadata = [
            'readySessionId' => (int) $readySession->id,
            'conflictSessionId' => (int) $conflictSession->id,
            'dirtySessionId' => (int) $dirtySession->id,
            'pauseSessionId' => (int) $pauseSession->id,
            'pauseActiveInjectId' => (int) $pauseActiveInject->id,
            'recoverySessionId' => (int) $recoverySession->id,
            'recoveryActiveInjectId' => (int) $recoveryActiveInject->id,
            'recoveryPauseSessionId' => (int) $recoveryPauseSession->id,
            'recoveryUnknownSessionId' => (int) $recoveryUnknownSession->id,
            'recoveryGateSessionId' => (int) $recoveryGateSession->id,
            'recoveryPreparationSessionId' => (int) $recoveryPreparationSession->id,
            'recoveryPreparationTeamId' => (int) $recoveryPreparationTeam->id,
            'recoveryDebriefSessionId' => (int) $recoveryDebriefSession->id,
            'recoveryCompleteSessionId' => (int) $recoveryCompleteSession->id,
            'securitySessionId' => (int) $securitySession->id,
            'completedSessionId' => (int) $completedSession->id,
            'cancelledHistorySessionId' => (int) $cancelledHistorySession->id,
            'removedHistorySessionId' => (int) $removedHistorySession->id,
            'cancelSessionId' => (int) $cancelSession->id,
            'cancelPausedSessionId' => (int) $cancelPausedSession->id,
            'cancelDebriefSessionId' => (int) $cancelDebriefSession->id,
            'legacyExerciseId' => (int) $legacyExercise->id,
            'conflictActiveInjectId' => (int) $conflictActiveInject->id,
            'dirtyActiveInjectId' => (int) $dirtyActiveInject->id,
            'tenantSlug' => 'e2e',
            'actorIds' => [
                'noncreatorAdmin' => (int) $admin->id,
            ],
            'actors' => [
                'facilitator' => $facilitator->email,
                'participant' => $participant->email,
                'unrelatedLearner' => $unrelatedLearner->email,
                'noncreatorAdmin' => $admin->email,
                'unmappedAdmin' => $unmappedAdmin->email,
                'foreignUser' => $foreignUser->email,
                'foreignAdmin' => $foreignAdmin->email,
                'platformAdmin' => 'superadmin@platform.local',
            ],
            'prerequisiteActors' => $prerequisiteActors,
        ];

        file_put_contents($metadataPath, json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->info('Metadata written to: '.$metadataPath);
        $this->info(json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return static::SUCCESS;
    }
}
