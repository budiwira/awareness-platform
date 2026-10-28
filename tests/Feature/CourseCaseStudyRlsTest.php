<?php

use App\Enums\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

function courseCaseStudyAppPdo(): PDO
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

function courseCaseStudySetContext(PDO $pdo, int $userId, string $role, ?string $tenantId): void
{
    $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
    $statement->execute([(string) $userId, $role, $tenantId ?? '']);
}

/** @return array<string, int|string> */
function seedCommittedCourseCaseStudyRlsFixture(): array
{
    $owner = DB::connection('pgsql_owner');

    return $owner->transaction(function () use ($owner): array {
        $tenantId = (string) $owner->table('tenants')->insertGetId(['id' => (string) Str::uuid(), 'name' => 'Case RLS', 'slug' => 'case-rls-'.uniqid(), 'created_at' => now(), 'updated_at' => now()], 'id');
        $foreignTenantId = (string) $owner->table('tenants')->insertGetId(['id' => (string) Str::uuid(), 'name' => 'Foreign Case RLS', 'slug' => 'foreign-case-rls-'.uniqid(), 'created_at' => now(), 'updated_at' => now()], 'id');
        $platformId = $owner->table('users')->insertGetId(['name' => 'Case Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $learnerId = $owner->table('users')->insertGetId(['name' => 'Case Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $otherLearnerId = $owner->table('users')->insertGetId(['name' => 'Other Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $foreignLearnerId = $owner->table('users')->insertGetId(['name' => 'Foreign Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $foreignTenantId, 'role' => UserRole::User->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $adminId = $owner->table('users')->insertGetId(['name' => 'Case Admin', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenantId, 'role' => UserRole::TenantAdmin->value, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        $packageId = $owner->table('packages')->insertGetId(['name' => 'Case RLS', 'slug' => 'case-rls-'.uniqid(), 'price_monthly' => 100, 'max_users' => 100, 'features' => '[]', 'includes_all_modules' => false, 'is_active' => true, 'is_free' => false, 'created_at' => now(), 'updated_at' => now()]);
        $subscriptionId = $owner->table('subscriptions')->insertGetId(['tenant_id' => $tenantId, 'package_id' => $packageId, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()->subMinute(), 'ends_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]);
        $courseId = $owner->table('courses')->insertGetId(['code' => 'case-rls-'.uniqid(), 'created_by' => $platformId, 'created_at' => now(), 'updated_at' => now()]);
        $versionId = $owner->table('course_versions')->insertGetId(['course_id' => $courseId, 'version_number' => 1, 'state' => 'draft', 'title' => 'Case RLS', 'learning_objectives' => '[]', 'created_by' => $platformId, 'created_at' => now(), 'updated_at' => now()]);
        $moduleId = $owner->table('course_modules')->insertGetId(['course_version_id' => $versionId, 'title' => 'Module', 'position' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $itemId = $owner->table('learning_items')->insertGetId(['course_module_id' => $moduleId, 'type' => 'case_study', 'title' => 'Case', 'position' => 1, 'is_required' => false, 'estimated_duration_seconds' => 300, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('course_case_study_contents')->insert(['learning_item_id' => $itemId, 'instructions' => 'Rahasia', 'created_at' => now(), 'updated_at' => now()]);
        $sceneId = $owner->table('course_case_study_scenes')->insertGetId(['learning_item_id' => $itemId, 'position' => 1, 'situation' => 'Situasi rahasia', 'created_at' => now(), 'updated_at' => now()]);
        $bestOptionId = $owner->table('course_case_study_options')->insertGetId(['scene_id' => $sceneId, 'position' => 1, 'option_text' => 'Terbaik', 'quality' => 'best', 'feedback' => 'Rahasia terbaik', 'created_at' => now(), 'updated_at' => now()]);
        $poorOptionId = $owner->table('course_case_study_options')->insertGetId(['scene_id' => $sceneId, 'position' => 2, 'option_text' => 'Buruk', 'quality' => 'poor', 'feedback' => 'Rahasia buruk', 'created_at' => now(), 'updated_at' => now()]);
        $runtimeItemId = $owner->table('learning_items')->insertGetId(['course_module_id' => $moduleId, 'type' => 'case_study', 'title' => 'Case Runtime', 'position' => 2, 'is_required' => true, 'estimated_duration_seconds' => 300, 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('course_case_study_contents')->insert(['learning_item_id' => $runtimeItemId, 'instructions' => 'Runtime', 'created_at' => now(), 'updated_at' => now()]);
        $runtimeSceneId = $owner->table('course_case_study_scenes')->insertGetId(['learning_item_id' => $runtimeItemId, 'position' => 1, 'situation' => 'Situasi runtime', 'created_at' => now(), 'updated_at' => now()]);
        $runtimeBestOptionId = $owner->table('course_case_study_options')->insertGetId(['scene_id' => $runtimeSceneId, 'position' => 1, 'option_text' => 'Runtime terbaik', 'quality' => 'best', 'feedback' => 'Runtime aman', 'created_at' => now(), 'updated_at' => now()]);
        $owner->table('course_case_study_options')->insert(['scene_id' => $runtimeSceneId, 'position' => 2, 'option_text' => 'Runtime buruk', 'quality' => 'poor', 'feedback' => 'Runtime tidak aman', 'created_at' => now(), 'updated_at' => now()]);
        $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
        $owner->table('course_versions')->where('id', $versionId)->update(['state' => 'published', 'published_by' => $platformId, 'published_at' => now(), 'updated_at' => now()]);
        $owner->table('package_course')->insert(['package_id' => $packageId, 'course_id' => $courseId, 'created_by' => $platformId, 'created_at' => now()]);
        $assignmentId = $owner->table('course_assignments')->insertGetId(['tenant_id' => $tenantId, 'learner_id' => $learnerId, 'course_id' => $courseId, 'course_version_id' => $versionId, 'assigned_by' => $adminId, 'status' => 'assigned', 'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $submittedAt = now();
        $submissionId = $owner->table('course_case_study_submissions')->insertGetId(['tenant_id' => $tenantId, 'user_id' => $learnerId, 'course_assignment_id' => $assignmentId, 'course_version_id' => $versionId, 'learning_item_id' => $itemId, 'score' => 0, 'submitted_at' => $submittedAt, 'completed_at' => $submittedAt, 'created_at' => $submittedAt]);
        $decisionId = $owner->table('course_case_study_decisions')->insertGetId(['submission_id' => $submissionId, 'scene_id' => $sceneId, 'selected_option_id' => $poorOptionId, 'created_at' => now()]);
        $owner->statement('SET CONSTRAINTS ALL DEFERRED');

        return compact('tenantId', 'foreignTenantId', 'platformId', 'learnerId', 'otherLearnerId', 'foreignLearnerId', 'adminId', 'packageId', 'subscriptionId', 'courseId', 'versionId', 'moduleId', 'itemId', 'sceneId', 'bestOptionId', 'poorOptionId', 'runtimeItemId', 'runtimeSceneId', 'runtimeBestOptionId', 'assignmentId', 'submissionId', 'decisionId');
    });
}

/** @param array<string, int|string> $fixture */
function cleanupCommittedCourseCaseStudyRlsFixture(array $fixture): void
{
    $owner = DB::connection('pgsql_owner');
    $tables = ['course_certificates', 'course_case_study_decisions', 'course_case_study_submissions', 'course_case_study_options', 'course_case_study_scenes', 'course_case_study_contents', 'learning_items', 'course_modules', 'course_versions'];

    $owner->transaction(function () use ($owner, $fixture, $tables): void {
        $submissionIds = $owner->table('course_case_study_submissions')->where('course_assignment_id', $fixture['assignmentId'])->pluck('id');
        foreach ($tables as $table) {
            $owner->statement("ALTER TABLE {$table} DISABLE TRIGGER USER");
        }
        try {
            $owner->table('audit_logs')->where('tenant_id', $fixture['tenantId'])->delete();
            $owner->table('course_case_study_decisions')->whereIn('submission_id', $submissionIds)->delete();
            $owner->table('course_case_study_submissions')->whereIn('id', $submissionIds)->delete();
            $owner->table('course_item_completions')->where('course_assignment_id', $fixture['assignmentId'])->delete();
            $owner->table('course_certificates')->where('course_assignment_id', $fixture['assignmentId'])->delete();
            $owner->table('course_assignments')->where('id', $fixture['assignmentId'])->delete();
            $owner->table('package_course')->where('course_id', $fixture['courseId'])->delete();
            $owner->table('course_case_study_options')->whereIn('scene_id', [$fixture['sceneId'], $fixture['runtimeSceneId']])->delete();
            $owner->table('course_case_study_scenes')->whereIn('id', [$fixture['sceneId'], $fixture['runtimeSceneId']])->delete();
            $owner->table('course_case_study_contents')->whereIn('learning_item_id', [$fixture['itemId'], $fixture['runtimeItemId']])->delete();
            $owner->table('learning_items')->whereIn('id', [$fixture['itemId'], $fixture['runtimeItemId']])->delete();
            $owner->table('course_modules')->where('id', $fixture['moduleId'])->delete();
            $owner->table('course_versions')->where('id', $fixture['versionId'])->delete();
            $owner->table('courses')->where('id', $fixture['courseId'])->delete();
        } finally {
            $owner->statement('SET CONSTRAINTS ALL IMMEDIATE');
            foreach (array_reverse($tables) as $table) {
                $owner->statement("ALTER TABLE {$table} ENABLE TRIGGER USER");
            }
            $owner->statement('SET CONSTRAINTS ALL DEFERRED');
        }
    });

    $owner->table('subscriptions')->where('id', $fixture['subscriptionId'])->delete();
    $owner->table('packages')->where('id', $fixture['packageId'])->delete();
    $owner->table('users')->whereIn('id', [$fixture['platformId'], $fixture['learnerId'], $fixture['otherLearnerId'], $fixture['foreignLearnerId'], $fixture['adminId']])->delete();
    $owner->table('tenants')->whereIn('id', [$fixture['tenantId'], $fixture['foreignTenantId']])->delete();
}

test('case study tables use command-specific RLS and evidence has no update or delete policy', function () {
    foreach (['course_case_study_contents', 'course_case_study_scenes', 'course_case_study_options', 'course_case_study_submissions', 'course_case_study_decisions', 'course_content_imports'] as $table) {
        $relation = DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table]);
        $commands = collect(DB::select("SELECT cmd FROM pg_policies WHERE schemaname = 'public' AND tablename = ?", [$table]))->pluck('cmd');

        expect($relation->relrowsecurity)->toBeTrue()
            ->and($commands)->not->toContain('ALL');
    }

    foreach (['course_case_study_submissions', 'course_case_study_decisions'] as $table) {
        $policies = collect(DB::select("SELECT cmd, with_check FROM pg_policies WHERE schemaname = 'public' AND tablename = ?", [$table]));
        $commands = $policies->pluck('cmd');
        expect($commands)->toContain('SELECT', 'INSERT')
            ->not->toContain('UPDATE', 'DELETE')
            ->and(trim((string) $policies->firstWhere('cmd', 'INSERT')->with_check))->not->toBe('false');
    }
});

test('runtime evidence commit validates case study foreign keys as awareness app', function () {
    $fixture = seedCommittedCourseCaseStudyRlsFixture();
    $pdo = courseCaseStudyAppPdo();

    try {
        courseCaseStudySetContext($pdo, (int) $fixture['learnerId'], UserRole::User->value, (string) $fixture['tenantId']);
        $pdo->beginTransaction();

        $submissionId = (int) $pdo->query("INSERT INTO course_case_study_submissions (tenant_id, user_id, course_assignment_id, course_version_id, learning_item_id, score, submitted_at, completed_at, created_at) VALUES ('{$fixture['tenantId']}', {$fixture['learnerId']}, {$fixture['assignmentId']}, {$fixture['versionId']}, {$fixture['runtimeItemId']}, 100, now(), now(), now()) RETURNING id")->fetchColumn();
        $pdo->exec("INSERT INTO course_case_study_decisions (submission_id, scene_id, selected_option_id, created_at) VALUES ({$submissionId}, {$fixture['runtimeSceneId']}, {$fixture['runtimeBestOptionId']}, now())");
        $pdo->commit();

        $owner = DB::connection('pgsql_owner');
        expect($owner->table('course_case_study_submissions')->where('id', $submissionId)->count())->toBe(1)
            ->and($owner->table('course_case_study_decisions')->where('submission_id', $submissionId)->count())->toBe(1)
            ->and((bool) $owner->selectOne("SELECT has_column_privilege('awareness_app', 'course_case_study_submissions', 'id', 'UPDATE') AS allowed")->allowed)->toBeFalse();

        foreach (['id', 'score', 'user_id', 'tenant_id', 'course_assignment_id', 'course_version_id', 'learning_item_id', 'submitted_at', 'completed_at'] as $column) {
            expect(fn () => $pdo->exec("UPDATE course_case_study_submissions SET {$column} = {$column} WHERE id = {$submissionId}"))
                ->toThrow(PDOException::class);
        }
        expect(fn () => $pdo->exec("DELETE FROM course_case_study_submissions WHERE id = {$submissionId}"))
            ->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("UPDATE course_case_study_decisions SET selected_option_id = selected_option_id WHERE submission_id = {$submissionId}"))
            ->toThrow(PDOException::class)
            ->and(fn () => $pdo->exec("DELETE FROM course_case_study_decisions WHERE submission_id = {$submissionId}"))
            ->toThrow(PDOException::class);
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        cleanupCommittedCourseCaseStudyRlsFixture($fixture);
    }
});

test('awareness app enforces authored and evidence isolation without super admin evidence bypass', function () {
    $fixture = seedCommittedCourseCaseStudyRlsFixture();
    $pdo = courseCaseStudyAppPdo();

    try {
        $role = $pdo->query('SELECT current_user, rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetch(PDO::FETCH_ASSOC);
        expect($role['current_user'])->toBe('awareness_app')
            ->and($role['rolsuper'])->toBeFalse()
            ->and($role['rolbypassrls'])->toBeFalse();

        courseCaseStudySetContext($pdo, (int) $fixture['learnerId'], UserRole::User->value, (string) $fixture['tenantId']);
        expect((int) $pdo->query('SELECT count(*) FROM course_case_study_submissions')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM course_case_study_decisions')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM course_case_study_options')->fetchColumn())->toBe(4);
        expect(fn () => $pdo->exec("UPDATE course_case_study_submissions SET score=100 WHERE id={$fixture['submissionId']}"))->toThrow(PDOException::class);
        expect(fn () => $pdo->exec("DELETE FROM course_case_study_decisions WHERE id={$fixture['decisionId']}"))->toThrow(PDOException::class);

        courseCaseStudySetContext($pdo, (int) $fixture['otherLearnerId'], UserRole::User->value, (string) $fixture['tenantId']);
        expect((int) $pdo->query('SELECT count(*) FROM course_case_study_submissions')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM course_case_study_decisions')->fetchColumn())->toBe(0);

        courseCaseStudySetContext($pdo, (int) $fixture['foreignLearnerId'], UserRole::User->value, (string) $fixture['foreignTenantId']);
        expect((int) $pdo->query('SELECT count(*) FROM course_case_study_submissions')->fetchColumn())->toBe(0);

        courseCaseStudySetContext($pdo, (int) $fixture['platformId'], UserRole::SuperAdmin->value, null);
        expect((int) $pdo->query('SELECT count(*) FROM course_case_study_contents')->fetchColumn())->toBe(2)
            ->and((int) $pdo->query('SELECT count(*) FROM course_case_study_submissions')->fetchColumn())->toBe(0);

        $rejectPublished = function (string $sql) use ($pdo): void {
            $pdo->beginTransaction();
            try {
                expect($pdo->exec($sql))->toBe(0);
            } finally {
                $pdo->rollBack();
            }
        };
        $rejectPublished("UPDATE course_case_study_contents SET instructions='Dilarang' WHERE learning_item_id={$fixture['itemId']}");
        $rejectPublished("DELETE FROM course_case_study_options WHERE id={$fixture['poorOptionId']}");
        $rejectPublished("UPDATE course_case_study_scenes SET learning_item_id=learning_item_id+999 WHERE id={$fixture['sceneId']}");

        $pdo->beginTransaction();
        try {
            $draftCourseId = (int) $pdo->query("INSERT INTO courses (code, created_by, created_at, updated_at) VALUES ('case-draft-".uniqid()."', {$fixture['platformId']}, now(), now()) RETURNING id")->fetchColumn();
            $draftVersionId = (int) $pdo->query("INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, created_at, updated_at) VALUES ({$draftCourseId}, 1, 'draft', 'Draft Case', '[]', {$fixture['platformId']}, now(), now()) RETURNING id")->fetchColumn();
            $draftModuleId = (int) $pdo->query("INSERT INTO course_modules (course_version_id, title, position, created_at, updated_at) VALUES ({$draftVersionId}, 'Module', 1, now(), now()) RETURNING id")->fetchColumn();
            $draftItemId = (int) $pdo->query("INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES ({$draftModuleId}, 'case_study', 'Draft Case', 1, true, now(), now()) RETURNING id")->fetchColumn();
            $pdo->exec("INSERT INTO course_case_study_contents (learning_item_id, instructions, created_at, updated_at) VALUES ({$draftItemId}, 'Instruksi', now(), now())");
            $draftSceneId = (int) $pdo->query("INSERT INTO course_case_study_scenes (learning_item_id, position, situation, created_at, updated_at) VALUES ({$draftItemId}, 1, 'Situasi', now(), now()) RETURNING id")->fetchColumn();
            $pdo->exec("INSERT INTO course_case_study_options (scene_id, position, option_text, quality, feedback, created_at, updated_at) VALUES ({$draftSceneId}, 1, 'A', 'best', 'Aman', now(), now()), ({$draftSceneId}, 2, 'B', 'poor', 'Tidak aman', now(), now())");
            $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
            expect($pdo->exec("UPDATE course_case_study_contents SET instructions='Diperbarui' WHERE learning_item_id={$draftItemId}"))->toBe(1)
                ->and($pdo->exec("DELETE FROM learning_items WHERE id={$draftItemId}"))->toBe(1);
            $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
        } finally {
            $pdo->rollBack();
        }

        courseCaseStudySetContext($pdo, (int) $fixture['platformId'], UserRole::SuperAdmin->value, null);
        $pdo->beginTransaction();
        try {
            $importCourseId = (int) $pdo->query("INSERT INTO courses (code, created_by, created_at, updated_at) VALUES ('case-import-".uniqid()."', {$fixture['platformId']}, now(), now()) RETURNING id")->fetchColumn();
            $importVersionId = (int) $pdo->query("INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, created_at, updated_at) VALUES ({$importCourseId}, 1, 'draft', 'Import Case', '[]', {$fixture['platformId']}, now(), now()) RETURNING id")->fetchColumn();
            $importModuleId = (int) $pdo->query("INSERT INTO course_modules (course_version_id, title, position, created_at, updated_at) VALUES ({$importVersionId}, 'Module', 1, now(), now()) RETURNING id")->fetchColumn();
            $importItemId = (int) $pdo->query("INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES ({$importModuleId}, 'case_study', 'Imported Case', 1, true, now(), now()) RETURNING id")->fetchColumn();
            $pdo->exec("INSERT INTO course_case_study_contents (learning_item_id, instructions, created_at, updated_at) VALUES ({$importItemId}, 'Instruksi', now(), now())");
            $pdo->exec("INSERT INTO course_content_imports (source_type, source_id, target_course_version_id, target_learning_item_id, imported_by, imported_at, source_checksum) VALUES ('legacy_case_study', 999, {$importVersionId}, {$importItemId}, {$fixture['platformId']}, now(), '".str_repeat('a', 64)."')");
            expect((int) $pdo->query('SELECT count(*) FROM course_content_imports')->fetchColumn())->toBe(1);

            courseCaseStudySetContext($pdo, (int) $fixture['adminId'], UserRole::TenantAdmin->value, (string) $fixture['tenantId']);
            expect((int) $pdo->query('SELECT count(*) FROM course_content_imports')->fetchColumn())->toBe(0);
        } finally {
            $pdo->rollBack();
        }

        courseCaseStudySetContext($pdo, (int) $fixture['adminId'], UserRole::TenantAdmin->value, (string) $fixture['tenantId']);
        $pdo->beginTransaction();
        try {
            expect(fn () => $pdo->exec("INSERT INTO course_content_imports (source_type, source_id, target_course_version_id, target_learning_item_id, imported_by, imported_at, source_checksum) VALUES ('legacy_case_study', 998, {$fixture['versionId']}, {$fixture['itemId']}, {$fixture['adminId']}, now(), '".str_repeat('b', 64)."')"))
                ->toThrow(PDOException::class);
        } finally {
            $pdo->rollBack();
        }

        courseCaseStudySetContext($pdo, (int) $fixture['learnerId'], UserRole::User->value, (string) $fixture['tenantId']);
        $pdo->beginTransaction();
        try {
            $runtimeSubmissionId = (int) $pdo->query("INSERT INTO course_case_study_submissions (tenant_id, user_id, course_assignment_id, course_version_id, learning_item_id, score, submitted_at, completed_at, created_at) VALUES ('{$fixture['tenantId']}', {$fixture['learnerId']}, {$fixture['assignmentId']}, {$fixture['versionId']}, {$fixture['runtimeItemId']}, 100, now(), now(), now()) RETURNING id")->fetchColumn();
            expect($runtimeSubmissionId)->toBeGreaterThan(0)
                ->and($pdo->exec("INSERT INTO course_case_study_decisions (submission_id, scene_id, selected_option_id, created_at) VALUES ({$runtimeSubmissionId}, {$fixture['runtimeSceneId']}, {$fixture['runtimeBestOptionId']}, now())"))->toBe(1);
        } finally {
            $pdo->rollBack();
        }

        $assertRejected = function (string $sql) use ($pdo): void {
            $pdo->beginTransaction();
            try {
                expect(fn () => $pdo->exec($sql))->toThrow(PDOException::class);
            } finally {
                $pdo->rollBack();
            }
        };
        $assertRejected("INSERT INTO course_case_study_submissions (tenant_id, user_id, course_assignment_id, course_version_id, learning_item_id, score, submitted_at, completed_at, created_at) VALUES ('{$fixture['tenantId']}', {$fixture['otherLearnerId']}, {$fixture['assignmentId']}, {$fixture['versionId']}, {$fixture['runtimeItemId']}, 100, now(), now(), now())");
        $assertRejected("INSERT INTO course_case_study_submissions (tenant_id, user_id, course_assignment_id, course_version_id, learning_item_id, score, submitted_at, completed_at, created_at) VALUES ('{$fixture['tenantId']}', {$fixture['learnerId']}, {$fixture['assignmentId']}, {$fixture['versionId']}, 999999999, 100, now(), now(), now())");
        $assertRejected("INSERT INTO course_case_study_decisions (submission_id, scene_id, selected_option_id, created_at) VALUES ({$fixture['submissionId']}, {$fixture['runtimeSceneId']}, {$fixture['runtimeBestOptionId']}, now())");

        courseCaseStudySetContext($pdo, (int) $fixture['platformId'], UserRole::SuperAdmin->value, null);
        $assertRejected("INSERT INTO course_case_study_submissions (tenant_id, user_id, course_assignment_id, course_version_id, learning_item_id, score, submitted_at, completed_at, created_at) VALUES ('{$fixture['tenantId']}', {$fixture['learnerId']}, {$fixture['assignmentId']}, {$fixture['versionId']}, {$fixture['runtimeItemId']}, 100, now(), now(), now())");
    } finally {
        cleanupCommittedCourseCaseStudyRlsFixture($fixture);
    }
});

test('two genuinely concurrent Case Study submissions converge on one canonical result', function () {
    $fixture = seedCommittedCourseCaseStudyRlsFixture();
    $connection = config('database.connections.pgsql_owner');
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $connection['host'], $connection['port'], $connection['database']);
    $prefix = 'case-runtime-'.bin2hex(random_bytes(5));
    $readyPaths = [sys_get_temp_dir()."/{$prefix}-a.ready", sys_get_temp_dir()."/{$prefix}-b.ready"];
    $processes = [];
    $locker = new PDO($dsn, $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $observer = new PDO($dsn, $connection['username'], $connection['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $decisions = json_encode([[
        'scene_id' => (int) $fixture['runtimeSceneId'],
        'selected_option_id' => (int) $fixture['runtimeBestOptionId'],
    ]], JSON_THROW_ON_ERROR);

    try {
        $locker->beginTransaction();
        $lock = $locker->prepare('SELECT id FROM course_assignments WHERE id = ? FOR UPDATE');
        $lock->execute([$fixture['assignmentId']]);

        foreach (['a', 'b'] as $index => $worker) {
            $process = new Process([
                PHP_BINARY,
                base_path('tests/Support/course-case-study-concurrency-worker.php'),
                (string) $fixture['learnerId'],
                (string) $fixture['tenantId'],
                (string) $fixture['assignmentId'],
                (string) $fixture['runtimeItemId'],
                $decisions,
                $readyPaths[$index],
                "{$prefix}-{$worker}",
            ], base_path(), timeout: 20, env: [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'pgsql',
                'DB_DATABASE' => config('database.connections.pgsql.database'),
                'DB_OWNER_DATABASE' => config('database.connections.pgsql_owner.database'),
                'DB_URL' => '',
                'COURSE_TEST_DATABASE' => getenv('COURSE_TEST_DATABASE'),
                'GLOBAL_TEST_DATABASE' => getenv('GLOBAL_TEST_DATABASE'),
                'DB_USERNAME' => getenv('DB_APP_USERNAME'),
                'DB_PASSWORD' => getenv('DB_APP_PASSWORD'),
                'DB_OWNER_USERNAME' => config('database.connections.pgsql_owner.username'),
                'DB_OWNER_PASSWORD' => config('database.connections.pgsql_owner.password'),
            ]);
            $process->start();
            $processes[] = $process;
        }

        $deadline = microtime(true) + 8;
        do {
            if (collect($readyPaths)->every(fn (string $path): bool => is_file($path))) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect(collect($readyPaths)->every(fn (string $path): bool => is_file($path)))->toBeTrue();

        $blocked = 0;
        do {
            $query = $observer->prepare('SELECT count(DISTINCT activity.pid)
                FROM pg_locks locks
                JOIN pg_stat_activity activity ON activity.pid = locks.pid
                WHERE activity.application_name LIKE ? AND NOT locks.granted');
            $query->execute(["{$prefix}-%"]);
            $blocked = (int) $query->fetchColumn();
            if ($blocked === 2) {
                break;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        expect($blocked)->toBe(2, json_encode(array_map(fn (Process $process): array => [
            'running' => $process->isRunning(),
            'exit_code' => $process->getExitCode(),
            'stdout' => $process->getOutput(),
            'stderr' => $process->getErrorOutput(),
        ], $processes), JSON_THROW_ON_ERROR));
        $locker->commit();

        $results = [];
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());
            $results[] = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        $owner = DB::connection('pgsql_owner');
        expect(collect($results)->pluck('submission_id')->unique())->toHaveCount(1)
            ->and($owner->table('course_case_study_submissions')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['runtimeItemId'])->count())->toBe(1)
            ->and($owner->table('course_case_study_decisions')->whereIn('submission_id', $owner->table('course_case_study_submissions')->where('learning_item_id', $fixture['runtimeItemId'])->select('id'))->count())->toBe(1)
            ->and($owner->table('course_item_completions')->where('course_assignment_id', $fixture['assignmentId'])->where('learning_item_id', $fixture['runtimeItemId'])->count())->toBe(1)
            ->and($owner->table('course_certificates')->where('course_assignment_id', $fixture['assignmentId'])->count())->toBe(1)
            ->and($owner->table('audit_logs')->where('action', 'course.case_study_submitted')->where('subject_id', (string) $results[0]['submission_id'])->count())->toBe(1);
    } finally {
        if ($locker->inTransaction()) {
            $locker->rollBack();
        }
        foreach ($processes as $process) {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        foreach ($readyPaths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
        cleanupCommittedCourseCaseStudyRlsFixture($fixture);
    }
});
