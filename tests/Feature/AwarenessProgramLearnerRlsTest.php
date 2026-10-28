<?php

use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function learnerProgramRlsPdo(): PDO
{
    return new PDO(
        sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
        env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
}

test('database learner policies expose only own Program ancestry and deny every write', function () {
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Learner Program RLS', 'slug' => 'learner-program-rls-'.uniqid()]);
    $foreignTenant = Tenant::on('pgsql_owner')->create(['name' => 'Foreign Program RLS', 'slug' => 'foreign-program-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@test.dev', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $admin = User::on('pgsql_owner')->create(['name' => 'Admin', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learners = collect(range(1, 2))->map(fn (int $index) => User::on('pgsql_owner')->create(['name' => "Learner {$index}", 'email' => uniqid()."-{$index}@test.dev", 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]));
    $nonparticipant = User::on('pgsql_owner')->create(['name' => 'Nonparticipant', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $foreignAdmin = User::on('pgsql_owner')->create(['name' => 'Foreign Admin', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $foreignLearner = User::on('pgsql_owner')->create(['name' => 'Foreign Learner', 'email' => uniqid().'@test.dev', 'password' => 'password', 'tenant_id' => $foreignTenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $packages = collect([$tenant, $foreignTenant])->map(function (Tenant $item, int $index): Package {
        $package = Package::on('pgsql_owner')->create([
            'name' => "Program RLS {$index}", 'slug' => 'program-rls-'.$index.'-'.uniqid(),
            'price_monthly' => 100, 'max_users' => 100, 'features' => ['training'],
            'includes_all_modules' => false, 'is_active' => true, 'is_free' => false,
        ]);
        Subscription::on('pgsql_owner')->create([
            'tenant_id' => $item->id, 'package_id' => $package->id, 'kind' => 'standard',
            'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(),
        ]);

        return $package;
    });

    $pdo = learnerProgramRlsPdo();
    $setContext = function (User $actor) use ($pdo): void {
        $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
        $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
    };
    $insertProgram = function (Tenant $programTenant, User $programAdmin, array $programLearners, Package $package, string $suffix, bool $createResolutions = true) use ($pdo, $setContext, $platform): array {
        $setContext($platform);
        $courseCode = 'learner-program-'.strtolower($suffix).'-'.uniqid();
        $courseId = (int) $pdo->query("INSERT INTO courses (code, created_by, created_at, updated_at) VALUES ('{$courseCode}', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $versionId = (int) $pdo->query("INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, created_at, updated_at) VALUES ({$courseId}, 1, 'draft', 'Course {$suffix}', '[]', {$platform->id}, now(), now()) RETURNING id")->fetchColumn();
        $pdo->exec("UPDATE course_versions SET state='published', published_by={$platform->id}, published_at=now() WHERE id={$versionId}");
        $pdo->exec("UPDATE courses SET current_published_version_id={$versionId} WHERE id={$courseId}");
        $pdo->exec("INSERT INTO package_course (package_id, course_id, created_by, created_at) VALUES ({$package->id}, {$courseId}, {$platform->id}, now())");

        $setContext($programAdmin);
        $programId = (int) $pdo->query("INSERT INTO awareness_programs (tenant_id, name, status, created_by, start_at, due_at, created_at, updated_at) VALUES ('{$programTenant->id}', 'Program {$suffix}', 'draft', {$programAdmin->id}, now() + interval '1 hour', now() + interval '1 day', now(), now()) RETURNING id")->fetchColumn();
        $programCourseId = (int) $pdo->query("INSERT INTO awareness_program_courses (tenant_id, awareness_program_id, course_id, course_version_id, position, created_at, updated_at) VALUES ('{$programTenant->id}', {$programId}, {$courseId}, NULL, 1, now(), now()) RETURNING id")->fetchColumn();
        $participants = [];
        foreach ($programLearners as $learner) {
            $participants[$learner->id] = (int) $pdo->query("INSERT INTO awareness_program_participants (tenant_id, awareness_program_id, learner_id, created_at, updated_at) VALUES ('{$programTenant->id}', {$programId}, {$learner->id}, now(), now()) RETURNING id")->fetchColumn();
        }
        $pdo->exec("UPDATE awareness_programs SET status='scheduled', scheduled_at=now(), scheduled_by={$programAdmin->id} WHERE id={$programId}");

        if ($createResolutions) {
            foreach ($programLearners as $learner) {
                $assignmentId = (int) $pdo->query("INSERT INTO course_assignments (tenant_id, learner_id, course_id, course_version_id, assigned_by, status, assigned_at, created_at, updated_at) VALUES ('{$programTenant->id}', {$learner->id}, {$courseId}, {$versionId}, {$programAdmin->id}, 'assigned', now(), now(), now()) RETURNING id")->fetchColumn();
                $participantId = $participants[$learner->id];
                $pdo->exec("INSERT INTO awareness_program_assignment_resolutions (tenant_id, awareness_program_id, awareness_program_participant_id, awareness_program_course_id, learner_id, course_id, course_version_id, course_assignment_id, outcome, resolved_at, created_at, updated_at) VALUES ('{$programTenant->id}', {$programId}, {$participantId}, {$programCourseId}, {$learner->id}, {$courseId}, {$versionId}, {$assignmentId}, 'reused', now(), now(), now())");
            }
        }

        return ['program_id' => $programId, 'course_id' => $courseId, 'version_id' => $versionId];
    };

    try {
        $pdo->beginTransaction();
        expect($pdo->query('SELECT current_database()')->fetchColumn())->toBe(config('database.connections.pgsql.database'))
            ->and($pdo->query('SELECT current_user')->fetchColumn())->toBe('awareness_app');
        $localProgram = $insertProgram($tenant, $admin, $learners->all(), $packages[0], 'Local');
        $foreignProgram = $insertProgram($foreignTenant, $foreignAdmin, [$foreignLearner], $packages[1], 'Foreign');

        $setContext($learners[0]);
        expect((int) $pdo->query('SELECT count(*) FROM awareness_programs')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_courses')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_participants')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_assignment_resolutions')->fetchColumn())->toBe(1);

        $setContext($learners[1]);
        expect((int) $pdo->query('SELECT count(*) FROM awareness_program_participants')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_assignment_resolutions')->fetchColumn())->toBe(1);

        $setContext($nonparticipant);
        expect((int) $pdo->query('SELECT count(*) FROM awareness_programs')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_courses')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_participants')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM awareness_program_assignment_resolutions')->fetchColumn())->toBe(0);

        $setContext($foreignLearner);
        expect((int) $pdo->query('SELECT count(*) FROM awareness_programs')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT id FROM awareness_programs')->fetchColumn())->toBe($foreignProgram['program_id']);

        $pinnedOnlyProgram = $insertProgram($tenant, $admin, [$learners[0]], $packages[0], 'Pinned', false);
        $setContext($platform);
        $nextVersionId = (int) $pdo->query("INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, published_by, published_at, created_at, updated_at) VALUES ({$pinnedOnlyProgram['course_id']}, 2, 'published', 'Course Pinned V2', '[]', {$platform->id}, {$platform->id}, now(), now(), now()) RETURNING id")->fetchColumn();
        $pdo->exec("UPDATE courses SET current_published_version_id={$nextVersionId} WHERE id={$pinnedOnlyProgram['course_id']}");

        $pinnedVersion = $pdo->prepare('SELECT count(*) FROM course_versions WHERE id = ?');
        $setContext($admin);
        $pinnedVersion->execute([$pinnedOnlyProgram['version_id']]);
        expect((int) $pinnedVersion->fetchColumn())->toBe(1);
        $setContext($foreignAdmin);
        $pinnedVersion->execute([$pinnedOnlyProgram['version_id']]);
        expect((int) $pinnedVersion->fetchColumn())->toBe(0);
        $setContext($learners[0]);
        $pinnedVersion->execute([$pinnedOnlyProgram['version_id']]);
        expect((int) $pinnedVersion->fetchColumn())->toBe(0);

        $setContext($learners[0]);
        $statement = $pdo->prepare('UPDATE awareness_programs SET name = ? WHERE id = ?');
        $statement->execute(['Tidak sah', $localProgram['program_id']]);
        $courseDelete = $pdo->prepare('DELETE FROM awareness_program_courses WHERE awareness_program_id = ?');
        $courseDelete->execute([$localProgram['program_id']]);
        expect($statement->rowCount())->toBe(0)
            ->and($courseDelete->rowCount())->toBe(0)
            ->and($pdo->query("SELECT has_table_privilege('awareness_app', 'awareness_program_participants', 'DELETE')")->fetchColumn())->toBeFalse()
            ->and(fn () => $pdo->exec("INSERT INTO awareness_programs (tenant_id, name, status, created_by, created_at, updated_at) VALUES ('{$tenant->id}', 'Tidak sah', 'draft', {$admin->id}, now(), now())"))->toThrow(PDOException::class);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Subscription::on('pgsql_owner')->whereIn('tenant_id', [$tenant->id, $foreignTenant->id])->delete();
        Package::on('pgsql_owner')->whereIn('id', $packages->pluck('id'))->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $admin->id, ...$learners->pluck('id')->all(), $nonparticipant->id, $foreignAdmin->id, $foreignLearner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereIn('id', [$tenant->id, $foreignTenant->id])->delete();
    }
});

test('learner SELECT policies add no SECURITY DEFINER function', function () {
    $policies = collect(DB::select("SELECT policyname, cmd FROM pg_policies WHERE schemaname = 'public' AND policyname LIKE 'awareness_program%learner_select'"));
    expect($policies)->toHaveCount(4)
        ->and($policies->pluck('cmd')->unique()->all())->toBe(['SELECT'])
        ->and(DB::select("SELECT proname FROM pg_proc JOIN pg_namespace ns ON ns.oid = pg_proc.pronamespace WHERE ns.nspname = 'public' AND prosecdef AND proname LIKE 'awareness_program%learner%'"))->toBe([]);
});
