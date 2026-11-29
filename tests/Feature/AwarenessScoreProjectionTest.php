<?php

use App\Enums\UserRole;
use App\Models\Badge;
use App\Models\CaseParticipation;
use App\Models\CaseStudy;
use App\Models\ModuleAssignment;
use App\Models\Package;
use App\Models\PhishingCampaign;
use App\Models\PhishingTarget;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\TtxExercise;
use App\Models\TtxScore;
use App\Models\User;
use App\Models\UserBadge;
use App\Services\LearnerDashboardReadModel;
use App\Support\Scoring\AwarenessScoreProjection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    DB::statement("SELECT set_config('app.role', 'super_admin', false)");
});

/** @return array{tenant: Tenant, learner: User, peer: User, admin: User} */
function awarenessEvidenceFixture(array $features): array
{
    $tenant = Tenant::factory()->create();
    $package = Package::create([
        'name' => 'Awareness Evidence '.uniqid(),
        'slug' => 'awareness-evidence-'.uniqid(),
        'price_monthly' => 0,
        'max_users' => 100,
        'features' => $features,
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subMinute(),
    ]);

    return [
        'tenant' => $tenant,
        'learner' => User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::User,
            'show_on_leaderboard' => true,
        ]),
        'peer' => User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::User,
            'show_on_leaderboard' => true,
        ]),
        'admin' => User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]),
    ];
}

/** @return array{module: TrainingModule, quiz: Quiz} */
function awarenessLegacyQuiz(User $learner, int $score): array
{
    $module = TrainingModule::create([
        'title' => 'Legacy Awareness '.uniqid(),
        'content' => 'Materi legacy untuk evidence.',
        'duration_minutes' => 10,
        'status' => 'published',
        'is_active' => true,
    ]);
    $quiz = Quiz::create([
        'training_module_id' => $module->id,
        'title' => 'Legacy Quiz '.uniqid(),
        'passing_score' => 70,
        'duration_minutes' => 15,
        'is_active' => true,
    ]);
    QuizAttempt::create([
        'quiz_id' => $quiz->id,
        'user_id' => $learner->id,
        'tenant_id' => $learner->tenant_id,
        'status' => 'submitted',
        'score' => $score,
        'passed' => $score >= 70,
        'started_at' => now()->subMinute(),
        'submitted_at' => now(),
        'answers' => [],
    ]);

    return compact('module', 'quiz');
}

test('canonical projection keeps no evidence assignment only and sent only unassessed', function () {
    $fixture = awarenessEvidenceFixture(['training', 'phishing']);
    $module = TrainingModule::create([
        'title' => 'Assigned Only '.uniqid(), 'content' => 'Belum dimulai',
        'duration_minutes' => 10, 'status' => 'published', 'is_active' => true,
    ]);
    ModuleAssignment::create([
        'tenant_id' => $fixture['tenant']->id,
        'user_id' => $fixture['learner']->id,
        'training_module_id' => $module->id,
        'status' => 'assigned',
    ]);
    $campaign = PhishingCampaign::create([
        'tenant_id' => $fixture['tenant']->id,
        'title' => 'Sent only', 'sender_name' => 'IT', 'subject' => 'Simulasi',
        'body_template' => 'Konten', 'status' => 'running', 'created_by' => $fixture['admin']->id,
    ]);
    PhishingTarget::create([
        'campaign_id' => $campaign->id, 'user_id' => $fixture['learner']->id,
        'token' => bin2hex(random_bytes(32)), 'status' => 'sent',
    ]);

    $score = app(AwarenessScoreProjection::class)->forLearner($fixture['learner']);

    expect($score['status'])->toBe('unassessed')
        ->and($score['overall'])->toBe(0)
        ->and($score['display'])->toBe('Belum Dinilai')
        ->and(collect($score['breakdown'])->firstWhere('key', 'completion')['evaluated'])->toBeFalse()
        ->and(collect($score['breakdown'])->firstWhere('key', 'phishing_awareness')['evaluated'])->toBeFalse();
});

test('validated phishing click is assessed negative evidence and cross tenant click is rejected', function () {
    $fixture = awarenessEvidenceFixture(['phishing']);
    $campaign = PhishingCampaign::create([
        'tenant_id' => $fixture['tenant']->id,
        'title' => 'Validated click', 'sender_name' => 'IT', 'subject' => 'Simulasi',
        'body_template' => 'Konten', 'status' => 'completed', 'created_by' => $fixture['admin']->id,
    ]);
    $valid = PhishingTarget::create([
        'campaign_id' => $campaign->id, 'user_id' => $fixture['learner']->id,
        'token' => bin2hex(random_bytes(32)), 'status' => 'clicked', 'clicked_at' => now(),
    ]);
    $foreign = awarenessEvidenceFixture(['phishing']);
    $foreignCampaign = PhishingCampaign::create([
        'tenant_id' => $foreign['tenant']->id,
        'title' => 'Foreign click', 'sender_name' => 'IT', 'subject' => 'Simulasi',
        'body_template' => 'Konten', 'status' => 'completed', 'created_by' => $foreign['admin']->id,
    ]);
    PhishingTarget::create([
        'campaign_id' => $foreignCampaign->id, 'user_id' => $fixture['learner']->id,
        'token' => bin2hex(random_bytes(32)), 'status' => 'clicked', 'clicked_at' => now(),
    ]);

    $before = $valid->fresh()->getAttributes();
    $score = app(AwarenessScoreProjection::class)->forLearner($fixture['learner']);

    expect($score['status'])->toBe('assessed')
        ->and($score['overall'])->toBe(0)
        ->and(collect($score['breakdown'])->firstWhere('key', 'phishing_awareness')['evaluated'])->toBeTrue()
        ->and($valid->fresh()->getAttributes())->toBe($before);
});

test('scored legacy quiz is consistent on My Score leaderboard and Dashboard backend', function () {
    $fixture = awarenessEvidenceFixture(['training']);
    awarenessLegacyQuiz($fixture['learner'], 80);

    $myScore = $this->actingAs($fixture['learner'])->get(route('user.score'))->assertOk();
    $leaderboard = $this->actingAs($fixture['learner'])->get(route('user.leaderboard.index'))->assertOk();
    $dashboard = app(LearnerDashboardReadModel::class)->forLearner($fixture['learner']);

    $myScoreValue = $myScore->viewData('page')['props']['score'];
    $leaderboardValue = $leaderboard->viewData('page')['props']['currentUserData'];
    expect($myScoreValue['status'])->toBe('assessed')
        ->and($myScoreValue['overall'])->toBe(40)
        ->and($leaderboardValue['status'])->toBe('assessed')
        ->and($leaderboardValue['score'])->toBe(40)
        ->and($dashboard['awareness_score']['status'])->toBe('assessed')
        ->and($dashboard['awareness_score']['overall'])->toBe(40);
});

test('completed case and valid TTX score are evaluative only when entitled', function () {
    $fixture = awarenessEvidenceFixture(['case_studies', 'ttx']);
    $case = CaseStudy::create([
        'title' => 'Case Evidence '.uniqid(), 'description' => 'Decision evidence',
        'difficulty' => 'beginner', 'duration_minutes' => 10, 'is_active' => true,
    ]);
    CaseParticipation::create([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['learner']->id,
        'case_study_id' => $case->id, 'status' => 'completed', 'score' => 60,
        'decisions' => [], 'completed_at' => now(),
    ]);
    $exercise = TtxExercise::create([
        'tenant_id' => $fixture['tenant']->id, 'title' => 'TTX Evidence '.uniqid(),
    ]);
    TtxScore::create([
        'tenant_id' => $fixture['tenant']->id, 'exercise_id' => $exercise->id,
        'user_id' => $fixture['learner']->id, 'score' => 80,
    ]);

    $score = app(AwarenessScoreProjection::class)->forLearner($fixture['learner']);
    expect($score['status'])->toBe('assessed')
        ->and($score['overall'])->toBe(70)
        ->and(collect($score['breakdown'])->firstWhere('key', 'case')['evaluated'])->toBeTrue()
        ->and(collect($score['breakdown'])->firstWhere('key', 'ttx')['evaluated'])->toBeTrue();

    $locked = awarenessEvidenceFixture(['training']);
    $lockedCase = CaseParticipation::create([
        'tenant_id' => $locked['tenant']->id, 'user_id' => $locked['learner']->id,
        'case_study_id' => $case->id, 'status' => 'completed', 'score' => 100,
        'decisions' => [], 'completed_at' => now(),
    ]);
    expect($lockedCase)->not->toBeNull();
    $lockedScore = app(AwarenessScoreProjection::class)->forLearner($locked['learner']);
    expect($lockedScore['status'])->toBe('unassessed')
        ->and($lockedScore['overall'])->toBe(0)
        ->and(collect($lockedScore['breakdown'])->firstWhere('key', 'case')['locked'])->toBeTrue();
});

test('projection rejects mixed tenant and wrong role subjects without mutating badge history', function () {
    $fixture = awarenessEvidenceFixture(['training']);
    $foreign = awarenessEvidenceFixture(['training']);
    awarenessLegacyQuiz($fixture['learner'], 90);
    $badge = Badge::create([
        'name' => 'Historical Badge '.uniqid(), 'description' => 'Already awarded',
        'icon' => 'shield', 'category' => 'learning',
        'criteria_type' => 'awareness_score_threshold', 'criteria_value' => 90, 'is_active' => true,
    ]);
    $award = UserBadge::create([
        'tenant_id' => $fixture['tenant']->id, 'user_id' => $fixture['learner']->id,
        'badge_id' => $badge->id, 'earned_at' => now()->subDay(),
    ]);
    $before = $award->fresh()->getAttributes();

    $projection = app(AwarenessScoreProjection::class);
    expect(fn () => $projection->forLearners(collect([$fixture['learner'], $foreign['learner']])))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => $projection->forLearner($fixture['admin']))
        ->toThrow(AuthorizationException::class);

    $projection->forLearner($fixture['learner']);
    expect($award->fresh()->getAttributes())->toBe($before);
    $this->actingAs($fixture['admin'])->get(route('user.score'))->assertForbidden();
});
