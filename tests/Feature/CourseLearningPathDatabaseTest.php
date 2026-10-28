<?php

use App\Enums\UserRole;
use App\Models\Course;
use App\Models\LearningPath;
use App\Models\LearningPathCourse;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function learningPathConstraintRejects(Closure $operation): void
{
    expect(fn () => DB::transaction($operation))->toThrow(QueryException::class);
}

test('Learning Path database constraints protect identity lifecycle order and references', function () {
    $actor = User::factory()->superAdmin()->create();
    $course = Course::query()->forceCreate(['code' => 'lp-constraint-a', 'created_by' => $actor->id]);
    $other = Course::query()->forceCreate(['code' => 'lp-constraint-b', 'created_by' => $actor->id]);
    $path = LearningPath::query()->create(['code' => 'constraint-path', 'name' => 'Constraint Path', 'status' => 'draft', 'created_by' => $actor->id, 'updated_by' => $actor->id]);
    LearningPathCourse::query()->create(['learning_path_id' => $path->id, 'course_id' => $course->id, 'position' => 1, 'is_required' => true]);

    learningPathConstraintRejects(fn () => LearningPath::query()->create(['code' => 'constraint-path', 'name' => 'Duplicate', 'status' => 'draft', 'created_by' => $actor->id, 'updated_by' => $actor->id]));
    learningPathConstraintRejects(fn () => LearningPath::query()->create(['code' => 'Invalid Code', 'name' => 'Invalid', 'status' => 'draft', 'created_by' => $actor->id, 'updated_by' => $actor->id]));
    learningPathConstraintRejects(fn () => DB::table('learning_paths')->insert(['code' => 'invalid-status', 'name' => 'Invalid', 'status' => 'published', 'created_by' => $actor->id, 'updated_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]));
    learningPathConstraintRejects(fn () => $path->forceFill(['code' => 'changed-code'])->save());
    learningPathConstraintRejects(fn () => LearningPathCourse::query()->create(['learning_path_id' => $path->id, 'course_id' => $course->id, 'position' => 2, 'is_required' => true]));
    learningPathConstraintRejects(fn () => LearningPathCourse::query()->create(['learning_path_id' => $path->id, 'course_id' => $other->id, 'position' => 1, 'is_required' => true]));
    learningPathConstraintRejects(fn () => LearningPathCourse::query()->create(['learning_path_id' => $path->id, 'course_id' => $other->id, 'position' => 0, 'is_required' => true]));
    learningPathConstraintRejects(fn () => LearningPathCourse::query()->create(['learning_path_id' => $path->id, 'course_id' => PHP_INT_MAX, 'position' => 2, 'is_required' => true]));

    expect($path->fresh()->code)->toBe('constraint-path')
        ->and($path->courseEntries()->count())->toBe(1);
});

test('Learning Path RLS permits Platform mutation Tenant active-only read and denies Learner access', function () {
    $owner = DB::connection('pgsql_owner');
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Path RLS', 'slug' => 'path-rls-'.uniqid()]);
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $tenantAdmin = User::on('pgsql_owner')->create(['name' => 'Tenant', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);
    $courseId = $owner->table('courses')->insertGetId(['code' => 'lp-rls-course-'.uniqid(), 'created_by' => $platform->id, 'created_at' => now(), 'updated_at' => now()]);
    $activeId = $owner->table('learning_paths')->insertGetId(['code' => 'rls-active-'.uniqid(), 'name' => 'Active', 'status' => 'active', 'created_by' => $platform->id, 'updated_by' => $platform->id, 'created_at' => now(), 'updated_at' => now()]);
    $draftId = $owner->table('learning_paths')->insertGetId(['code' => 'rls-draft-'.uniqid(), 'name' => 'Draft', 'status' => 'draft', 'created_by' => $platform->id, 'updated_by' => $platform->id, 'created_at' => now(), 'updated_at' => now()]);
    $owner->table('learning_path_courses')->insert(['learning_path_id' => $activeId, 'course_id' => $courseId, 'position' => 1, 'is_required' => true, 'created_at' => now(), 'updated_at' => now()]);

    try {
        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')), env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $role = $pdo->query('SELECT rolsuper, rolbypassrls FROM pg_roles WHERE rolname = current_user')->fetch(PDO::FETCH_ASSOC);
        expect($role['rolsuper'])->toBeFalse()->and($role['rolbypassrls'])->toBeFalse();
        $setContext = function (User $actor) use ($pdo): void {
            $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
            $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
        };

        $setContext($tenantAdmin);
        expect((int) $pdo->query('SELECT count(*) FROM learning_paths')->fetchColumn())->toBe(1)
            ->and((int) $pdo->query('SELECT count(*) FROM learning_path_courses')->fetchColumn())->toBe(1)
            ->and($pdo->exec("UPDATE learning_paths SET name = 'Denied' WHERE id = {$activeId}"))->toBe(0);

        $setContext($learner);
        expect((int) $pdo->query('SELECT count(*) FROM learning_paths')->fetchColumn())->toBe(0)
            ->and((int) $pdo->query('SELECT count(*) FROM learning_path_courses')->fetchColumn())->toBe(0);

        $setContext($platform);
        expect((int) $pdo->query('SELECT count(*) FROM learning_paths')->fetchColumn())->toBe(2)
            ->and($pdo->exec("UPDATE learning_paths SET name = 'Platform Updated' WHERE id = {$draftId}"))->toBe(1);
    } finally {
        $owner->table('learning_path_courses')->whereIn('learning_path_id', [$activeId, $draftId])->delete();
        $owner->table('learning_paths')->whereIn('id', [$activeId, $draftId])->delete();
        $owner->table('courses')->where('id', $courseId)->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $tenantAdmin->id, $learner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }
});

test('Learning Path migration uses explicit RLS without SECURITY DEFINER', function () {
    foreach (['learning_paths', 'learning_path_courses'] as $table) {
        expect(DB::selectOne('SELECT relrowsecurity FROM pg_class WHERE oid = ?::regclass', [$table])->relrowsecurity)->toBeTrue();
    }
    $definitions = DB::select("SELECT pg_get_functiondef(p.oid) AS definition FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE n.nspname = 'public' AND p.proname = 'prevent_learning_path_code_mutation'");
    expect(collect($definitions)->pluck('definition')->implode("\n"))->not->toContain('SECURITY DEFINER');
});
