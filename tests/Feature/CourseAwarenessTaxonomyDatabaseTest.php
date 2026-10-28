<?php

use App\Enums\UserRole;
use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

function awarenessTaxonomyFixture(): array
{
    $platform = User::factory()->superAdmin()->create();
    $course = Course::query()->forceCreate([
        'code' => 'taxonomy-'.uniqid(),
        'next_version_number' => 2,
        'created_by' => $platform->id,
    ]);
    $version = CourseVersion::query()->forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Kesadaran Phishing',
        'learning_objectives' => [],
        'created_by' => $platform->id,
    ]);
    $course->forceFill(['current_draft_version_id' => $version->id])->save();

    return compact('platform', 'course', 'version');
}

function taxonomyRejects(Closure $operation): void
{
    expect(fn () => DB::transaction($operation))->toThrow(QueryException::class);
}

test('awareness catalogs enforce normalized stable unique identity', function () {
    $topic = AwarenessTopic::query()->create(['code' => 'phishing', 'name' => 'Phishing', 'is_active' => true]);
    $audience = AwarenessAudience::query()->create(['code' => 'general-workforce', 'name' => 'General Workforce', 'is_active' => true]);

    taxonomyRejects(fn () => AwarenessTopic::query()->create(['code' => 'phishing', 'name' => 'Duplicate']));
    taxonomyRejects(fn () => AwarenessAudience::query()->create(['code' => 'General Workforce', 'name' => 'Invalid']));
    taxonomyRejects(fn () => $topic->forceFill(['code' => 'social-engineering'])->save());

    expect($topic->fresh()->code)->toBe('phishing')
        ->and($audience->fresh()->code)->toBe('general-workforce');
});

test('version mappings are unique reject invalid ancestry and protect used taxonomy deletion', function () {
    $fixture = awarenessTaxonomyFixture();
    $topic = AwarenessTopic::query()->create(['code' => 'data-handling', 'name' => 'Data Handling']);
    $audience = AwarenessAudience::query()->create(['code' => 'management', 'name' => 'Management']);

    $fixture['version']->awarenessTopics()->attach($topic->id);
    $fixture['version']->awarenessAudiences()->attach($audience->id);

    taxonomyRejects(fn () => DB::table('course_version_awareness_topics')->insert([
        'course_version_id' => $fixture['version']->id,
        'awareness_topic_id' => $topic->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]));
    taxonomyRejects(fn () => DB::table('course_version_awareness_audiences')->insert([
        'course_version_id' => $fixture['version']->id,
        'awareness_audience_id' => PHP_INT_MAX,
        'created_at' => now(),
        'updated_at' => now(),
    ]));
    taxonomyRejects(fn () => $topic->delete());

    expect($fixture['version']->awarenessTopics()->pluck('awareness_topics.id')->all())->toBe([$topic->id])
        ->and($fixture['version']->awarenessAudiences()->pluck('awareness_audiences.id')->all())->toBe([$audience->id]);
});

test('published mappings are immutable while retirement and deactivation preserve history', function () {
    $fixture = awarenessTaxonomyFixture();
    $topic = AwarenessTopic::query()->create(['code' => 'incident-reporting', 'name' => 'Incident Reporting']);
    $audience = AwarenessAudience::query()->create(['code' => 'security-personnel', 'name' => 'Security Personnel']);
    $fixture['version']->awarenessTopics()->attach($topic->id);
    $fixture['version']->awarenessAudiences()->attach($audience->id);

    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $fixture['version']->forceFill(['state' => 'published', 'published_by' => $fixture['platform']->id, 'published_at' => now()])->save();
    DB::table('courses')->where('id', $fixture['course']->id)->update([
        'current_draft_version_id' => null,
        'current_published_version_id' => $fixture['version']->id,
    ]);
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

    taxonomyRejects(fn () => $fixture['version']->awarenessTopics()->detach($topic->id));
    taxonomyRejects(fn () => $fixture['version']->awarenessAudiences()->sync([]));

    $topic->update(['is_active' => false]);
    $audience->update(['is_active' => false]);
    $fixture['course']->forceFill([
        'retired_at' => now(),
        'retired_by' => $fixture['platform']->id,
        'retirement_reason' => 'Digantikan materi baru.',
    ])->save();

    expect($fixture['version']->awarenessTopics()->first()->is_active)->toBeFalse()
        ->and($fixture['version']->awarenessAudiences()->first()->is_active)->toBeFalse();
});

test('awareness taxonomy RLS exposes mutation only to an active Platform Admin', function () {
    $platform = User::on('pgsql_owner')->create(['name' => 'Platform', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => true]);
    $inactive = User::on('pgsql_owner')->create(['name' => 'Inactive', 'email' => uniqid().'@example.test', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'is_active' => false]);
    $tenant = Tenant::on('pgsql_owner')->create(['name' => 'Taxonomy Tenant', 'slug' => 'taxonomy-'.uniqid()]);
    $tenantAdmin = User::on('pgsql_owner')->create(['name' => 'Tenant', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::TenantAdmin, 'is_active' => true]);
    $learner = User::on('pgsql_owner')->create(['name' => 'Learner', 'email' => uniqid().'@example.test', 'password' => 'password', 'tenant_id' => $tenant->id, 'role' => UserRole::User, 'is_active' => true]);

    try {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', config('database.connections.pgsql.host'), config('database.connections.pgsql.port'), config('database.connections.pgsql.database')),
            env('DB_APP_USERNAME'),
            env('DB_APP_PASSWORD'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $setContext = function (User $actor) use ($pdo): void {
            $statement = $pdo->prepare("SELECT set_config('app.user_id', ?, false), set_config('app.role', ?, false), set_config('app.tenant_id', ?, false)");
            $statement->execute([(string) $actor->id, $actor->role->value, $actor->tenant_id ?? '']);
        };

        foreach ([$tenantAdmin, $learner, $inactive] as $denied) {
            $setContext($denied);
            expect(fn () => $pdo->exec("INSERT INTO awareness_topics (code, name, is_active, created_at, updated_at) VALUES ('denied-".$denied->id."', 'Denied', true, now(), now())"))
                ->toThrow(PDOException::class);
        }

        $setContext($platform);
        expect($pdo->exec("INSERT INTO awareness_topics (code, name, is_active, created_at, updated_at) VALUES ('platform-topic', 'Platform Topic', true, now(), now())"))->toBe(1);
    } finally {
        DB::connection('pgsql_owner')->table('awareness_topics')->where('code', 'platform-topic')->delete();
        User::on('pgsql_owner')->whereIn('id', [$platform->id, $inactive->id, $tenantAdmin->id, $learner->id])->forceDelete();
        Tenant::on('pgsql_owner')->whereKey($tenant->id)->delete();
    }
});
