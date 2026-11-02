<?php

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;

function curriculumAppPdo(): PDO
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

test('curriculum RLS adds only narrow learner and historical assignment reads', function () {
    $expected = [
        'learning_items' => ['learning_items_assigned_learner_select', 'learning_items_assigned_tenant_admin_select', 'learning_items_platform_authoring'],
        'article_contents' => ['article_contents_assigned_learner_select', 'article_contents_platform_authoring'],
        'media_assets' => ['media_assets_assigned_learner_select', 'media_assets_platform_authoring'],
        'video_contents' => ['video_contents_assigned_learner_select', 'video_contents_platform_authoring'],
        'video_caption_tracks' => ['video_caption_tracks_assigned_learner_select', 'video_caption_tracks_platform_authoring'],
        'quiz_placements' => ['quiz_placements_course_learner_select', 'quiz_placements_platform_authoring', 'quiz_placements_tenant_reporting_select'],
    ];

    foreach ($expected as $table => $expectedPolicies) {
        $relation = DB::selectOne(
            'SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass',
            [$table],
        );
        $policies = DB::select(
            "SELECT policyname FROM pg_policies WHERE schemaname = 'public' AND tablename = ? ORDER BY policyname",
            [$table],
        );

        expect($relation->relrowsecurity)->toBeTrue()
            ->and(collect($policies)->pluck('policyname')->all())->toBe($expectedPolicies);
    }
});

test('runtime RLS hides Course curriculum while preserving authorized legacy Quiz execution', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Curriculum RLS', 'slug' => 'curriculum-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create([
        'name' => 'Platform Curriculum Author',
        'email' => 'curriculum-platform-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::SuperAdmin,
        'is_active' => true,
    ]);
    $inactivePlatform = User::on('pgsql_owner')->create([
        'name' => 'Inactive Curriculum Author',
        'email' => 'curriculum-inactive-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::SuperAdmin,
        'is_active' => false,
    ]);
    $tenantAdmin = User::on('pgsql_owner')->create([
        'name' => 'Tenant Curriculum Admin',
        'email' => 'curriculum-tenant-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::TenantAdmin,
        'tenant_id' => $tenant->id,
        'is_active' => true,
    ]);
    $learner = User::on('pgsql_owner')->create([
        'name' => 'Curriculum Learner',
        'email' => 'curriculum-learner-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::User,
        'tenant_id' => $tenant->id,
        'is_active' => true,
    ]);

    $fixture = $owner->transaction(function () use ($owner, $platform, $tenant, $learner): array {
        $now = now();
        $courseId = $owner->table('courses')->insertGetId([
            'code' => 'curriculum-rls-'.uniqid(),
            'created_by' => $platform->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $versionId = $owner->table('course_versions')->insertGetId([
            'course_id' => $courseId,
            'version_number' => 1,
            'state' => 'draft',
            'title' => 'Draft Course Rahasia',
            'learning_objectives' => '[]',
            'created_by' => $platform->id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $courseModuleId = $owner->table('course_modules')->insertGetId([
            'course_version_id' => $versionId,
            'title' => 'Modul Rahasia',
            'position' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $itemId = $owner->table('learning_items')->insertGetId([
            'course_module_id' => $courseModuleId,
            'type' => 'article',
            'title' => 'Artikel Rahasia',
            'position' => 1,
            'is_required' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $owner->table('article_contents')->insert([
            'learning_item_id' => $itemId,
            'content_html' => '<p>Konten Course rahasia.</p>',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $courseQuizId = $owner->table('quizzes')->insertGetId([
            'training_module_id' => null,
            'course_version_id' => $versionId,
            'purpose' => null,
            'title' => 'Course Quiz Rahasia',
            'passing_score' => 80,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $courseQuestionId = $owner->table('quiz_questions')->insertGetId([
            'quiz_id' => $courseQuizId,
            'position' => 1,
            'question' => 'Kunci Course?',
            'options' => '["A","B"]',
            'correct_index' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $quizItemId = $owner->table('learning_items')->insertGetId([
            'course_module_id' => $courseModuleId,
            'type' => 'quiz',
            'title' => 'Quiz Rahasia',
            'position' => 2,
            'is_required' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $owner->table('quiz_placements')->insert([
            'learning_item_id' => $quizItemId,
            'quiz_id' => $courseQuizId,
            'purpose' => 'posttest',
            'base_attempt_limit' => 3,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $legacyModuleId = $owner->table('training_modules')->insertGetId([
            'title' => 'Legacy RLS',
            'content' => 'Legacy',
            'duration_minutes' => 10,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $legacyQuizId = $owner->table('quizzes')->insertGetId([
            'training_module_id' => $legacyModuleId,
            'course_version_id' => null,
            'purpose' => 'posttest',
            'title' => 'Legacy Quiz RLS',
            'passing_score' => 70,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $legacyQuestionId = $owner->table('quiz_questions')->insertGetId([
            'quiz_id' => $legacyQuizId,
            'position' => 1,
            'question' => 'Legacy?',
            'options' => '["A","B"]',
            'correct_index' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $assignmentId = $owner->table('module_assignments')->insertGetId([
            'tenant_id' => $tenant->id,
            'user_id' => $learner->id,
            'training_module_id' => $legacyModuleId,
            'status' => 'assigned',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return compact(
            'courseId', 'versionId', 'courseModuleId', 'itemId', 'quizItemId', 'courseQuizId', 'courseQuestionId',
            'legacyModuleId', 'legacyQuizId', 'legacyQuestionId', 'assignmentId',
        );
    });

    try {
        $pdo = curriculumAppPdo();
        $setContext = function (User $actor) use ($pdo): void {
            $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
            $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
        };

        expect((int) $pdo->query('SELECT count(*) FROM learning_items')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM quizzes')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM quiz_questions')->fetchColumn())->toBe(0);

        $setContext($tenantAdmin);
        expect((int) $pdo->query('SELECT count(*) FROM learning_items')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM quizzes')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM quiz_questions')->fetchColumn())->toBe(0);

        $setContext($learner);
        expect((int) $pdo->query('SELECT count(*) FROM learning_items')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query("SELECT count(*) FROM quizzes WHERE id = {$fixture['courseQuizId']}")->fetchColumn())->toBe(0)
            ->and((int) $pdo->query("SELECT count(*) FROM quiz_questions WHERE id = {$fixture['courseQuestionId']}")->fetchColumn())->toBe(0)
            ->and((int) $pdo->query("SELECT count(*) FROM quizzes WHERE id = {$fixture['legacyQuizId']}")->fetchColumn())->toBe(1)
            ->and((int) $pdo->query("SELECT count(*) FROM quiz_questions WHERE id = {$fixture['legacyQuestionId']}")->fetchColumn())->toBe(1);

        $setContext($inactivePlatform);
        expect((int) $pdo->query('SELECT count(*) FROM learning_items')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM quizzes')->fetchColumn())->toBe(0);

        $setContext($platform);
        expect((int) $pdo->query('SELECT count(*) FROM learning_items')->fetchColumn())->toBe(2)
            ->and((int) $pdo->query('SELECT count(*) FROM article_contents')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM quizzes')->fetchColumn())->toBe(2)
            ->and((int) $pdo->query('SELECT count(*) FROM quiz_questions')->fetchColumn())->toBe(2)
            ->and($pdo->exec("UPDATE article_contents SET content_html = '<p>Draft diperbarui.</p>' WHERE learning_item_id = {$fixture['itemId']}"))->toBe(1);
    } finally {
        $owner->table('module_assignments')->where('id', $fixture['assignmentId'])->delete();
        $owner->table('quiz_questions')->where('id', $fixture['legacyQuestionId'])->delete();
        $owner->table('quizzes')->where('id', $fixture['legacyQuizId'])->delete();
        $owner->table('training_modules')->where('id', $fixture['legacyModuleId'])->delete();
        $owner->table('course_versions')->where('id', $fixture['versionId'])->delete();
        $owner->table('courses')->where('id', $fixture['courseId'])->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $inactivePlatform->id, $tenantAdmin->id, $learner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }
});

test('normal application role cannot mutate published curriculum descendants', function () {
    $platform = User::on('pgsql_owner')->create([
        'name' => 'Published Curriculum Author',
        'email' => 'published-curriculum-'.uniqid().'@example.test',
        'password' => 'password',
        'role' => UserRole::SuperAdmin,
        'is_active' => true,
    ]);
    $pdo = curriculumAppPdo();

    try {
        $pdo->beginTransaction();
        $context = $pdo->prepare("SELECT set_config('app.user_id', ?, true), set_config('app.role', 'super_admin', true), set_config('app.tenant_id', '', true)");
        $context->execute([(string) $platform->id]);

        $insertId = function (string $sql, array $bindings = []) use ($pdo): int {
            $statement = $pdo->prepare($sql);
            $statement->execute($bindings);

            return (int) $statement->fetchColumn();
        };
        $courseId = $insertId(
            'INSERT INTO courses (code, created_by, created_at, updated_at) VALUES (?, ?, now(), now()) RETURNING id',
            ['published-runtime-'.uniqid(), $platform->id],
        );
        $versionId = $insertId(
            "INSERT INTO course_versions (course_id, version_number, state, title, learning_objectives, created_by, created_at, updated_at) VALUES (?, 1, 'draft', 'Published Runtime', '[]', ?, now(), now()) RETURNING id",
            [$courseId, $platform->id],
        );
        $moduleId = $insertId(
            'INSERT INTO course_modules (course_version_id, title, position, created_at, updated_at) VALUES (?, ?, 1, now(), now()) RETURNING id',
            [$versionId, 'Module'],
        );
        $imageId = $insertId(
            "INSERT INTO media_assets (course_version_id, kind, storage_disk, storage_key, mime_type, byte_size, sha256, created_by, created_at) VALUES (?, 'image', 'private', ?, 'image/png', 100, ?, ?, now()) RETURNING id",
            [$versionId, 'course/'.uniqid().'/image.png', str_repeat('a', 64), $platform->id],
        );
        $videoAssetId = $insertId(
            "INSERT INTO media_assets (course_version_id, kind, storage_disk, storage_key, mime_type, byte_size, sha256, created_by, created_at) VALUES (?, 'video', 'private', ?, 'video/mp4', 100, ?, ?, now()) RETURNING id",
            [$versionId, 'course/'.uniqid().'/video.mp4', str_repeat('b', 64), $platform->id],
        );
        $captionAssetId = $insertId(
            "INSERT INTO media_assets (course_version_id, kind, storage_disk, storage_key, mime_type, byte_size, sha256, created_by, created_at) VALUES (?, 'caption', 'private', ?, 'text/vtt', 100, ?, ?, now()) RETURNING id",
            [$versionId, 'course/'.uniqid().'/caption.vtt', str_repeat('c', 64), $platform->id],
        );
        $articleItemId = $insertId(
            "INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES (?, 'article', 'Article', 1, true, now(), now()) RETURNING id",
            [$moduleId],
        );
        $pdo->exec("INSERT INTO article_contents (learning_item_id, content_html, created_at, updated_at) VALUES ({$articleItemId}, '<p>Article</p><img src=\"/course-media/{$imageId}\">', now(), now())");
        $videoItemId = $insertId(
            "INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES (?, 'video', 'Video', 2, true, now(), now()) RETURNING id",
            [$moduleId],
        );
        $pdo->exec("INSERT INTO video_contents (learning_item_id, source_type, media_asset_id, duration_seconds, created_at, updated_at) VALUES ({$videoItemId}, 'private', {$videoAssetId}, 120, now(), now())");
        $captionId = $insertId(
            "INSERT INTO video_caption_tracks (video_learning_item_id, language_code, label, source_type, media_asset_id, is_default, created_at, updated_at) VALUES (?, 'id', 'Indonesia', 'uploaded', ?, true, now(), now()) RETURNING id",
            [$videoItemId, $captionAssetId],
        );
        $quizItemId = $insertId(
            "INSERT INTO learning_items (course_module_id, type, title, position, is_required, created_at, updated_at) VALUES (?, 'quiz', 'Quiz', 3, true, now(), now()) RETURNING id",
            [$moduleId],
        );
        $quizId = $insertId(
            "INSERT INTO quizzes (training_module_id, course_version_id, purpose, title, passing_score, is_active, created_at, updated_at) VALUES (NULL, ?, NULL, 'Course Quiz', 80, true, now(), now()) RETURNING id",
            [$versionId],
        );
        $questionId = $insertId(
            "INSERT INTO quiz_questions (quiz_id, position, question, options, correct_index, created_at, updated_at) VALUES (?, 1, 'Question?', '[\"A\",\"B\"]', 0, now(), now()) RETURNING id",
            [$quizId],
        );
        $pdo->exec("INSERT INTO quiz_placements (learning_item_id, quiz_id, purpose, base_attempt_limit, created_at, updated_at) VALUES ({$quizItemId}, {$quizId}, 'posttest', 3, now(), now())");
        $pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
        $pdo->exec('SET CONSTRAINTS ALL DEFERRED');
        $pdo->exec("UPDATE course_versions SET state = 'published', published_by = {$platform->id}, published_at = now() WHERE id = {$versionId}");

        $rejectMutation = function (string $sql) use ($pdo): void {
            $pdo->exec('SAVEPOINT curriculum_mutation');
            try {
                expect(fn () => $pdo->exec($sql))->toThrow(PDOException::class);
            } finally {
                $pdo->exec('ROLLBACK TO SAVEPOINT curriculum_mutation');
                $pdo->exec('RELEASE SAVEPOINT curriculum_mutation');
            }
        };

        $rejectMutation("UPDATE learning_items SET title = 'Changed' WHERE id = {$articleItemId}");
        $rejectMutation("UPDATE article_contents SET content_html = '<p>Changed</p>' WHERE learning_item_id = {$articleItemId}");
        $rejectMutation("UPDATE media_assets SET original_filename = 'changed.png' WHERE id = {$imageId}");
        $rejectMutation("UPDATE video_contents SET duration_seconds = 121 WHERE learning_item_id = {$videoItemId}");
        $rejectMutation("UPDATE video_caption_tracks SET label = 'Changed' WHERE id = {$captionId}");
        $rejectMutation("UPDATE quiz_placements SET base_attempt_limit = 4 WHERE learning_item_id = {$quizItemId}");
        $rejectMutation("UPDATE quizzes SET title = 'Changed' WHERE id = {$quizId}");
        $rejectMutation("UPDATE quiz_questions SET question = 'Changed?' WHERE id = {$questionId}");
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        User::on('pgsql_owner')->whereKey($platform->id)->forceDelete();
    }
});
