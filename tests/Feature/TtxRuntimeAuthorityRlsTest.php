<?php

use App\Enums\TtxSessionInjectStatus;
use App\Enums\TtxSessionStatus;
use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\TtxActionItem;
use App\Models\TtxAfterActionSummary;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxSession;
use App\Models\TtxSessionEvaluation;
use App\Models\TtxSessionInject;
use App\Models\TtxSessionParticipant;
use App\Models\TtxSessionResponse;
use App\Models\TtxSessionResponsibilityAssignment;
use App\Models\TtxSessionTeam;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function ttxAuthorityRlsPdo(): PDO
{
    return new PDO(
        sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            config('database.connections.pgsql.host'),
            config('database.connections.pgsql.port'),
            config('database.connections.pgsql.database'),
        ),
        env('DB_APP_USERNAME'),
        env('DB_APP_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

function setTtxAuthorityRlsContext(PDO $pdo, ?Tenant $tenant, User $actor, string $role): void
{
    $statement = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)");
    $statement->execute([$tenant?->id ?? '', (string) $actor->id, $role]);
}

function ttxAuthorityRlsFixture(): array
{
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'TTX authority RLS', 'slug' => 'ttx-authority-'.uniqid()]);
    $subscription = grantOwnerTtxTestEntitlement($tenant);
    $facilitator = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Creator', 'email' => 'ttx-creator-'.uniqid().'@rls.test', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $otherAdmin = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Other admin', 'email' => 'ttx-other-admin-'.uniqid().'@rls.test', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $participant = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Participant', 'email' => 'ttx-participant-'.uniqid().'@rls.test', 'password' => 'password', 'role' => UserRole::User, 'is_active' => true]);
    $otherParticipant = User::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'name' => 'Other participant', 'email' => 'ttx-other-participant-'.uniqid().'@rls.test', 'password' => 'password', 'role' => UserRole::User, 'is_active' => true]);
    $platform = User::on('pgsql_owner')->create(['tenant_id' => null, 'name' => 'Platform', 'email' => 'ttx-platform-'.uniqid().'@rls.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $exercise = TtxExercise::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'title' => 'Authority exercise', 'scenario' => 'Private scenario']);
    $injectTemplate = TtxInject::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 1, 'title' => 'Released', 'description' => 'Released content']);
    $futureTemplate = TtxInject::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 2, 'title' => 'Future secret', 'description' => 'Future secret content']);
    $draftTemplate = TtxInject::on('pgsql_owner')->create(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'order' => 3, 'title' => 'Draft policy inject', 'description' => 'Draft policy content']);
    $session = TtxSession::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'exercise_id' => $exercise->id, 'title' => 'Authority session', 'created_by' => $facilitator->id, 'status' => TtxSessionStatus::InProgress, 'exercise_snapshot' => ['title' => 'Authority exercise', 'scenario' => 'Private scenario'], 'started_at' => now()]);
    $ownTeam = TtxSessionTeam::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'name' => 'Own team']);
    $otherTeam = TtxSessionTeam::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'name' => 'Other team']);
    $ownMembership = TtxSessionParticipant::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'user_id' => $participant->id, 'team_id' => $ownTeam->id, 'session_role' => 'security']);
    $otherMembership = TtxSessionParticipant::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'user_id' => $otherParticipant->id, 'team_id' => $otherTeam->id, 'session_role' => 'communications']);
    $releasedInject = TtxSessionInject::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'inject_id' => $injectTemplate->id, 'order' => 1, 'status' => TtxSessionInjectStatus::Active, 'inject_snapshot' => ['title' => 'Released'], 'released_at' => now(), 'released_by' => $facilitator->id]);
    $futureInject = TtxSessionInject::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'inject_id' => $futureTemplate->id, 'order' => 2, 'status' => TtxSessionInjectStatus::Pending, 'inject_snapshot' => ['title' => 'Future secret']]);
    $ownResponse = TtxSessionResponse::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'session_inject_id' => $releasedInject->id, 'session_team_id' => $ownTeam->id, 'decision' => 'Own response', 'submitted_by' => $participant->id, 'submitted_at' => now()]);
    $otherResponse = TtxSessionResponse::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'session_inject_id' => $releasedInject->id, 'session_team_id' => $otherTeam->id, 'decision' => 'Other response', 'submitted_by' => $otherParticipant->id, 'submitted_at' => now()]);
    $ownResponsibility = TtxSessionResponsibilityAssignment::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'session_team_id' => $ownTeam->id, 'playbook_phase_key' => 'detection', 'role' => 'primary']);
    $otherResponsibility = TtxSessionResponsibilityAssignment::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'session_team_id' => $otherTeam->id, 'playbook_phase_key' => 'coordination', 'role' => 'primary']);
    $evaluation = TtxSessionEvaluation::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'dimension' => 'detection_triage', 'rating' => 'effective', 'evidence' => 'Private evidence', 'finding' => 'Private finding', 'updated_by' => $facilitator->id]);
    $actionItem = TtxActionItem::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'title' => 'Private action', 'owner' => 'SOC', 'priority' => 'high', 'status' => 'open', 'created_by' => $facilitator->id, 'updated_by' => $facilitator->id]);
    $aar = TtxAfterActionSummary::on('pgsql_owner')->forceCreate(['tenant_id' => $tenant->id, 'session_id' => $session->id, 'overall_summary' => 'Safe summary', 'strengths' => 'Strength', 'improvement_areas' => 'Improve', 'key_lessons' => 'Lesson', 'updated_by' => $facilitator->id]);

    return compact('tenant', 'subscription', 'facilitator', 'otherAdmin', 'participant', 'otherParticipant', 'platform', 'exercise', 'injectTemplate', 'futureTemplate', 'draftTemplate', 'session', 'ownTeam', 'otherTeam', 'ownMembership', 'otherMembership', 'releasedInject', 'futureInject', 'ownResponse', 'otherResponse', 'ownResponsibility', 'otherResponsibility', 'evaluation', 'actionItem', 'aar');
}

function cleanupTtxAuthorityRlsFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    foreach (['ttx_session_evaluations', 'ttx_action_items', 'ttx_after_action_summaries', 'ttx_session_responses', 'ttx_session_responsibility_assignments', 'ttx_session_injects', 'ttx_session_participants', 'ttx_session_teams'] as $table) {
        $owner->table($table)->where('session_id', $fixture['session']->id)->delete();
    }
    $owner->table('ttx_sessions')->where('exercise_id', $fixture['exercise']->id)->delete();
    $owner->table('ttx_injects')->whereIn('id', [$fixture['injectTemplate']->id, $fixture['futureTemplate']->id, $fixture['draftTemplate']->id])->delete();
    $owner->table('ttx_exercises')->where('id', $fixture['exercise']->id)->delete();
    $owner->table('subscriptions')->where('id', $fixture['subscription']->id)->delete();
    User::on('pgsql_owner')->whereIn('id', [$fixture['facilitator']->id, $fixture['otherAdmin']->id, $fixture['participant']->id, $fixture['otherParticipant']->id, $fixture['platform']->id])->forceDelete();
    Tenant::on('pgsql_owner')->whereKey($fixture['tenant']->id)->delete();
}

test('TTX runtime policies are command-specific and contain no tenant-admin or super-admin evidence bypass', function () {
    $tables = ['ttx_sessions', 'ttx_session_teams', 'ttx_session_participants', 'ttx_session_injects', 'ttx_session_responses', 'ttx_session_responsibility_assignments', 'ttx_session_evaluations', 'ttx_action_items', 'ttx_after_action_summaries'];
    $policies = collect(DB::connection('pgsql_owner')->select("SELECT tablename, policyname, cmd, qual, with_check FROM pg_policies WHERE schemaname = 'public' AND tablename = ANY(?) ORDER BY tablename, cmd", ['{'.implode(',', $tables).'}']));

    expect($policies)->toHaveCount(36)
        ->and($policies->pluck('cmd')->unique()->sort()->values()->all())->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE'])
        ->and($policies->where('cmd', 'ALL'))->toBeEmpty();

    foreach ($tables as $table) {
        expect($policies->where('tablename', $table)->pluck('cmd')->sort()->values()->all())
            ->toBe(['DELETE', 'INSERT', 'SELECT', 'UPDATE']);
    }

    $definitions = $policies->flatMap(fn ($policy) => [$policy->qual, $policy->with_check])->filter()->implode(' ');
    expect($definitions)->not->toContain("= 'super_admin'");
});

test('awareness_app enforces creator participant team inject and evidence select authority', function () {
    $fixture = ttxAuthorityRlsFixture();

    try {
        $pdo = ttxAuthorityRlsPdo();
        expect($pdo->query('SELECT current_user')->fetchColumn())->toBe('awareness_app');

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['facilitator'], 'tenant_admin');
        foreach (['ttx_sessions', 'ttx_session_teams', 'ttx_session_participants', 'ttx_session_injects', 'ttx_session_responses', 'ttx_session_responsibility_assignments', 'ttx_session_evaluations', 'ttx_action_items', 'ttx_after_action_summaries'] as $table) {
            expect((int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn())->toBeGreaterThan(0);
        }

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['participant'], 'user');
        expect(array_map('intval', $pdo->query('SELECT id FROM ttx_sessions')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['session']->id])
            ->and(array_map('intval', $pdo->query('SELECT id FROM ttx_session_teams')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['ownTeam']->id])
            ->and(array_map('intval', $pdo->query('SELECT id FROM ttx_session_participants')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['ownMembership']->id])
            ->and(array_map('intval', $pdo->query('SELECT id FROM ttx_session_injects')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['releasedInject']->id])
            ->and(array_map('intval', $pdo->query('SELECT id FROM ttx_session_responses')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['ownResponse']->id])
            ->and(array_map('intval', $pdo->query('SELECT id FROM ttx_session_responsibility_assignments')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['ownResponsibility']->id])
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_session_evaluations')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_action_items')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_after_action_summaries')->fetchColumn())->toBe(0);

        foreach ([[$fixture['otherAdmin'], 'tenant_admin'], [$fixture['platform'], 'super_admin']] as [$actor, $role]) {
            setTtxAuthorityRlsContext($pdo, $role === 'super_admin' ? null : $fixture['tenant'], $actor, $role);
            foreach (['ttx_sessions', 'ttx_session_teams', 'ttx_session_participants', 'ttx_session_injects', 'ttx_session_responses', 'ttx_session_responsibility_assignments', 'ttx_session_evaluations', 'ttx_action_items', 'ttx_after_action_summaries'] as $table) {
                expect((int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn())->toBe(0);
            }
        }
    } finally {
        cleanupTtxAuthorityRlsFixture($fixture);
    }
});

test('awareness_app preserves safe discovery blocks no-entitlement runtime and denies evidence deletes', function () {
    $fixture = ttxAuthorityRlsFixture();

    try {
        $pdo = ttxAuthorityRlsPdo();
        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['participant'], 'user');
        DB::connection('pgsql_owner')->table('subscriptions')->where('id', $fixture['subscription']->id)->update(['status' => 'cancelled']);

        expect((int) $pdo->query('SELECT COUNT(*) FROM ttx_sessions')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_runtime_discover_sessions()')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_session_injects')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_session_responses')->fetchColumn())->toBe(0);

        DB::connection('pgsql_owner')->table('ttx_sessions')->where('id', $fixture['session']->id)->update(['status' => 'completed', 'completed_at' => now()]);
        expect((int) $pdo->query('SELECT COUNT(*) FROM ttx_sessions')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_after_action_summaries')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_session_evaluations')->fetchColumn())->toBe(0);

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['facilitator'], 'tenant_admin');
        foreach (['ttx_session_responses' => $fixture['ownResponse']->id, 'ttx_session_evaluations' => $fixture['evaluation']->id, 'ttx_action_items' => $fixture['actionItem']->id, 'ttx_after_action_summaries' => $fixture['aar']->id, 'ttx_sessions' => $fixture['session']->id, 'ttx_session_injects' => $fixture['releasedInject']->id] as $table => $id) {
            $delete = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
            $delete->execute([$id]);
            expect($delete->rowCount())->toBe(0);
        }
    } finally {
        cleanupTtxAuthorityRlsFixture($fixture);
    }
});

test('awareness_app exercises allowed runtime mutations and rejects unsupported hard deletes', function () {
    $fixture = ttxAuthorityRlsFixture();

    try {
        $owner = DB::connection('pgsql_owner');
        $owner->table('ttx_sessions')->where('id', $fixture['session']->id)->update(['status' => 'draft']);
        $pdo = ttxAuthorityRlsPdo();
        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['facilitator'], 'tenant_admin');

        $sessionInsert = $pdo->prepare("INSERT INTO ttx_sessions (tenant_id, exercise_id, title, status, exercise_snapshot, created_by, created_at, updated_at) VALUES (?, ?, ?, 'draft', ?::jsonb, ?, now(), now()) RETURNING id");
        $sessionInsert->execute([$fixture['tenant']->id, $fixture['exercise']->id, 'Runtime-created session', '{"title":"Safe"}', $fixture['facilitator']->id]);
        $createdSessionId = (int) $sessionInsert->fetchColumn();
        expect($createdSessionId)->toBeGreaterThan(0);

        $sessionUpdate = $pdo->prepare('UPDATE ttx_sessions SET title = ? WHERE id = ?');
        $sessionUpdate->execute(['Updated by creator', $fixture['session']->id]);
        expect($sessionUpdate->rowCount())->toBe(1);

        $teamInsert = $pdo->prepare('INSERT INTO ttx_session_teams (tenant_id, session_id, name, created_at, updated_at) VALUES (?, ?, ?, now(), now()) RETURNING id');
        $teamInsert->execute([$fixture['tenant']->id, $fixture['session']->id, 'Runtime team']);
        $createdTeamId = (int) $teamInsert->fetchColumn();
        $teamUpdate = $pdo->prepare('UPDATE ttx_session_teams SET description = ? WHERE id = ?');
        $teamUpdate->execute(['Updated preparation', $createdTeamId]);
        expect($teamUpdate->rowCount())->toBe(1);

        $participantDelete = $pdo->prepare('DELETE FROM ttx_session_participants WHERE id = ?');
        $participantDelete->execute([$fixture['otherMembership']->id]);
        expect($participantDelete->rowCount())->toBe(1);
        $participantInsert = $pdo->prepare('INSERT INTO ttx_session_participants (tenant_id, session_id, user_id, team_id, session_role, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now()) RETURNING id');
        $participantInsert->execute([$fixture['tenant']->id, $fixture['session']->id, $fixture['otherParticipant']->id, $createdTeamId, 'communications']);
        $createdParticipantId = (int) $participantInsert->fetchColumn();
        $participantUpdate = $pdo->prepare('UPDATE ttx_session_participants SET session_role = ? WHERE id = ?');
        $participantUpdate->execute(['management', $createdParticipantId]);
        expect($participantUpdate->rowCount())->toBe(1);

        $responsibilityInsert = $pdo->prepare('INSERT INTO ttx_session_responsibility_assignments (tenant_id, session_id, session_team_id, playbook_phase_key, role, created_at, updated_at) VALUES (?, ?, ?, ?, ?, now(), now()) RETURNING id');
        $responsibilityInsert->execute([$fixture['tenant']->id, $fixture['session']->id, $createdTeamId, 'recovery', 'support']);
        $createdResponsibilityId = (int) $responsibilityInsert->fetchColumn();
        $responsibilityUpdate = $pdo->prepare('UPDATE ttx_session_responsibility_assignments SET role = ? WHERE id = ?');
        $responsibilityUpdate->execute(['primary', $createdResponsibilityId]);
        expect($responsibilityUpdate->rowCount())->toBe(1);

        $injectInsert = $pdo->prepare("INSERT INTO ttx_session_injects (tenant_id, session_id, inject_id, \"order\", status, inject_snapshot, created_at, updated_at) VALUES (?, ?, ?, ?, 'pending', ?::jsonb, now(), now()) RETURNING id");
        $injectInsert->execute([$fixture['tenant']->id, $fixture['session']->id, $fixture['draftTemplate']->id, 3, '{"title":"Draft"}']);
        $createdInjectId = (int) $injectInsert->fetchColumn();
        $injectUpdate = $pdo->prepare('UPDATE ttx_session_injects SET inject_snapshot = ?::jsonb WHERE id = ?');
        $injectUpdate->execute(['{"title":"Updated draft"}', $createdInjectId]);
        expect($injectUpdate->rowCount())->toBe(0);

        $owner->table('ttx_sessions')->where('id', $fixture['session']->id)->update(['status' => 'in_progress']);
        $injectUpdate->execute(['{"title":"Updated during runtime"}', $createdInjectId]);
        expect($injectUpdate->rowCount())->toBe(1);
        $owner->table('ttx_sessions')->where('id', $fixture['session']->id)->update(['status' => 'draft']);

        $responsibilityDelete = $pdo->prepare('DELETE FROM ttx_session_responsibility_assignments WHERE id = ?');
        $responsibilityDelete->execute([$createdResponsibilityId]);
        $participantDelete->execute([$createdParticipantId]);
        $teamDelete = $pdo->prepare('DELETE FROM ttx_session_teams WHERE id = ?');
        $teamDelete->execute([$createdTeamId]);
        expect($responsibilityDelete->rowCount())->toBe(1)
            ->and($participantDelete->rowCount())->toBe(1)
            ->and($teamDelete->rowCount())->toBe(1);

        $owner->table('ttx_sessions')->where('id', $fixture['session']->id)->update(['status' => 'debrief']);
        $owner->table('ttx_after_action_summaries')->where('id', $fixture['aar']->id)->delete();

        $evaluationInsert = $pdo->prepare("INSERT INTO ttx_session_evaluations (tenant_id, session_id, dimension, rating, evidence, updated_by, created_at, updated_at) VALUES (?, ?, 'escalation_ownership', 'effective', 'Evidence', ?, now(), now()) RETURNING id");
        $evaluationInsert->execute([$fixture['tenant']->id, $fixture['session']->id, $fixture['facilitator']->id]);
        $createdEvaluationId = (int) $evaluationInsert->fetchColumn();
        $evaluationUpdate = $pdo->prepare("UPDATE ttx_session_evaluations SET rating = 'strong' WHERE id = ?");
        $evaluationUpdate->execute([$createdEvaluationId]);

        $actionInsert = $pdo->prepare("INSERT INTO ttx_action_items (tenant_id, session_id, title, owner, priority, status, created_by, updated_by, created_at, updated_at) VALUES (?, ?, 'Runtime action', 'SOC', 'medium', 'open', ?, ?, now(), now()) RETURNING id");
        $actionInsert->execute([$fixture['tenant']->id, $fixture['session']->id, $fixture['facilitator']->id, $fixture['facilitator']->id]);
        $createdActionId = (int) $actionInsert->fetchColumn();
        $actionUpdate = $pdo->prepare("UPDATE ttx_action_items SET status = 'completed' WHERE id = ?");
        $actionUpdate->execute([$createdActionId]);

        $aarInsert = $pdo->prepare("INSERT INTO ttx_after_action_summaries (tenant_id, session_id, overall_summary, strengths, improvement_areas, key_lessons, updated_by, created_at, updated_at) VALUES (?, ?, 'Summary', 'Strength', 'Improve', 'Lesson', ?, now(), now()) RETURNING id");
        $aarInsert->execute([$fixture['tenant']->id, $fixture['session']->id, $fixture['facilitator']->id]);
        $createdAarId = (int) $aarInsert->fetchColumn();
        $aarUpdate = $pdo->prepare("UPDATE ttx_after_action_summaries SET strengths = 'Updated strength' WHERE id = ?");
        $aarUpdate->execute([$createdAarId]);

        expect($evaluationUpdate->rowCount())->toBe(1)
            ->and($actionUpdate->rowCount())->toBe(1)
            ->and($aarUpdate->rowCount())->toBe(1);

        foreach (['ttx_sessions' => $fixture['session']->id, 'ttx_session_injects' => $createdInjectId, 'ttx_session_evaluations' => $createdEvaluationId, 'ttx_action_items' => $createdActionId, 'ttx_after_action_summaries' => $createdAarId] as $table => $id) {
            $delete = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
            $delete->execute([$id]);
            expect($delete->rowCount())->toBe(0);
        }

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['otherAdmin'], 'tenant_admin');
        $forbiddenUpdate = $pdo->prepare('UPDATE ttx_sessions SET title = ? WHERE id = ?');
        $forbiddenUpdate->execute(['Hijacked', $fixture['session']->id]);
        expect($forbiddenUpdate->rowCount())->toBe(0);
    } finally {
        cleanupTtxAuthorityRlsFixture($fixture);
    }
});

test('awareness_app permits creator pause resume and blocks paused participant response writes', function () {
    $fixture = ttxAuthorityRlsFixture();

    try {
        $pdo = ttxAuthorityRlsPdo();
        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['facilitator'], 'tenant_admin');
        $pause = $pdo->prepare("UPDATE ttx_sessions SET status = 'paused', updated_at = now() WHERE id = ?");
        $pause->execute([$fixture['session']->id]);
        expect($pause->rowCount())->toBe(1);

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['otherAdmin'], 'tenant_admin');
        $unauthorizedResume = $pdo->prepare("UPDATE ttx_sessions SET status = 'in_progress', updated_at = now() WHERE id = ?");
        $unauthorizedResume->execute([$fixture['session']->id]);
        expect($unauthorizedResume->rowCount())->toBe(0);

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['participant'], 'user');
        expect(array_map('intval', $pdo->query('SELECT id FROM ttx_session_injects')->fetchAll(PDO::FETCH_COLUMN)))
            ->toBe([$fixture['releasedInject']->id]);

        $update = $pdo->prepare('UPDATE ttx_session_responses SET decision = ?, revision = revision + 1 WHERE id = ?');
        $update->execute(['Paused update denied', $fixture['ownResponse']->id]);
        expect($update->rowCount())->toBe(0);

        $insert = $pdo->prepare('INSERT INTO ttx_session_responses (tenant_id, session_id, session_inject_id, session_team_id, decision, revision, submitted_by, submitted_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, now(), now(), now())');
        expect(fn () => $insert->execute([
            $fixture['tenant']->id,
            $fixture['session']->id,
            $fixture['releasedInject']->id,
            $fixture['ownTeam']->id,
            'Paused insert denied',
            $fixture['participant']->id,
        ]))->toThrow(PDOException::class);

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['facilitator'], 'tenant_admin');
        $resume = $pdo->prepare("UPDATE ttx_sessions SET status = 'in_progress', updated_at = now() WHERE id = ?");
        $resume->execute([$fixture['session']->id]);
        expect($resume->rowCount())->toBe(1)
            ->and(DB::connection('pgsql_owner')->table('ttx_session_responses')->where('id', $fixture['ownResponse']->id)->value('revision'))->toBe(1);
    } finally {
        cleanupTtxAuthorityRlsFixture($fixture);
    }
});

test('awareness_app permits one creator cancellation then blocks every post-cancel runtime write', function () {
    $fixture = ttxAuthorityRlsFixture();

    try {
        $pdo = ttxAuthorityRlsPdo();
        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['otherAdmin'], 'tenant_admin');
        $unauthorized = $pdo->prepare("UPDATE ttx_sessions SET status = 'cancelled', cancelled_at = now(), cancelled_by = ?, cancellation_reason = 'Unauthorized' WHERE id = ?");
        $unauthorized->execute([$fixture['otherAdmin']->id, $fixture['session']->id]);
        expect($unauthorized->rowCount())->toBe(0);

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['participant'], 'user');
        $unauthorized->execute([$fixture['participant']->id, $fixture['session']->id]);
        expect($unauthorized->rowCount())->toBe(0);

        setTtxAuthorityRlsContext($pdo, null, $fixture['platform'], 'super_admin');
        $unauthorized->execute([$fixture['platform']->id, $fixture['session']->id]);
        expect($unauthorized->rowCount())->toBe(0);

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['facilitator'], 'tenant_admin');
        $cancel = $pdo->prepare("UPDATE ttx_sessions SET status = 'cancelled', cancelled_at = now(), cancelled_by = ?, cancellation_reason = 'Runtime cancellation', updated_at = now() WHERE id = ?");
        $cancel->execute([$fixture['facilitator']->id, $fixture['session']->id]);
        expect($cancel->rowCount())->toBe(1);

        $sessionUpdate = $pdo->prepare('UPDATE ttx_sessions SET title = ? WHERE id = ?');
        $sessionUpdate->execute(['Must not change', $fixture['session']->id]);
        $injectUpdate = $pdo->prepare('UPDATE ttx_session_injects SET locked_at = now() WHERE id = ?');
        $injectUpdate->execute([$fixture['releasedInject']->id]);
        $responseUpdate = $pdo->prepare('UPDATE ttx_session_responses SET decision = ?, revision = revision + 1 WHERE id = ?');
        $responseUpdate->execute(['Must not change', $fixture['ownResponse']->id]);
        expect($sessionUpdate->rowCount())->toBe(0)
            ->and($injectUpdate->rowCount())->toBe(0)
            ->and($responseUpdate->rowCount())->toBe(0);

        setTtxAuthorityRlsContext($pdo, $fixture['tenant'], $fixture['participant'], 'user');
        DB::connection('pgsql_owner')->table('subscriptions')->where('id', $fixture['subscription']->id)->update(['status' => 'cancelled']);
        expect(array_map('intval', $pdo->query('SELECT id FROM ttx_sessions')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['session']->id])
            ->and(array_map('intval', $pdo->query('SELECT id FROM ttx_session_injects')->fetchAll(PDO::FETCH_COLUMN)))->toBe([$fixture['releasedInject']->id])
            ->and((int) $pdo->query('SELECT COUNT(*) FROM ttx_after_action_summaries')->fetchColumn())->toBe(0);
    } finally {
        cleanupTtxAuthorityRlsFixture($fixture);
    }
});
