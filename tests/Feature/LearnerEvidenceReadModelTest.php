<?php

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseCertificate;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseCompletionService;
use App\Services\CourseRetirementService;
use App\Services\LearnerEvidenceReadModel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** @return array<string, mixed> */
function learnerEvidenceFixture(int $requiredItemCount = 1, int $completedItemCount = 1): array
{
    $tenant = Tenant::factory()->create();
    $platform = User::factory()->superAdmin()->create();
    $admin = User::factory()->tenantAdmin()->create(['tenant_id' => $tenant->id]);
    $learner = User::factory()->create([
        'tenant_id' => $tenant->id,
        'role' => UserRole::User,
        'name' => 'Learner Evidence',
    ]);
    $package = Package::create([
        'name' => 'Evidence Package',
        'slug' => 'evidence-'.uniqid(),
        'price_monthly' => 0,
        'max_users' => 20,
        'features' => ['training'],
        'includes_all_modules' => false,
        'is_active' => true,
        'is_free' => false,
    ]);
    $subscription = Subscription::create([
        'tenant_id' => $tenant->id,
        'package_id' => $package->id,
        'kind' => 'standard',
        'status' => 'active',
        'started_at' => now()->subMinute(),
        'ends_at' => now()->addDay(),
    ]);
    $course = Course::forceCreate(['code' => 'evidence-'.uniqid(), 'created_by' => $platform->id]);
    $version = CourseVersion::forceCreate([
        'course_id' => $course->id,
        'version_number' => 1,
        'state' => 'draft',
        'title' => 'Course Bukti Historis',
        'learning_objectives' => [],
        'created_by' => $platform->id,
    ]);
    $module = CourseModule::forceCreate([
        'course_version_id' => $version->id,
        'title' => 'Modul',
        'position' => 1,
    ]);
    $items = collect(range(1, $requiredItemCount))->map(function (int $position) use ($module): LearningItem {
        $item = LearningItem::forceCreate([
            'course_module_id' => $module->id,
            'type' => 'article',
            'title' => 'Artikel Wajib '.$position,
            'position' => $position,
            'is_required' => true,
        ]);
        ArticleContent::forceCreate([
            'learning_item_id' => $item->id,
            'content_html' => '<p>Konten aman.</p>',
        ]);

        return $item;
    });
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');
    $version->forceFill([
        'state' => 'published',
        'published_by' => $platform->id,
        'published_at' => now(),
    ])->save();
    $course->forceFill(['current_published_version_id' => $version->id])->save();
    $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);
    $assignment = app(CourseAssignmentService::class)->create($admin, $learner->id, $course->id);
    $items->take($completedItemCount)->each(
        fn (LearningItem $item) => app(CourseCompletionService::class)->completeArticle($learner, $assignment->fresh(), $item->id)
    );
    $item = $items->first();

    return compact('tenant', 'platform', 'admin', 'learner', 'package', 'subscription', 'course', 'version', 'item', 'items', 'assignment');
}

test('in-progress Course appears in learning history with server-authoritative progress', function () {
    $fixture = learnerEvidenceFixture(requiredItemCount: 3, completedItemCount: 2);
    $history = app(LearnerEvidenceReadModel::class)->history($fixture['learner'])['history']['data'];

    expect($history)->toHaveCount(1)
        ->and($history[0]['status_label'])->toBe('Sedang dipelajari')
        ->and($history[0]['badge_variant'])->toBe('active')
        ->and($history[0]['progress'])->toBe([
            'completed_required' => 2,
            'required_total' => 3,
            'percentage' => 67,
        ])
        ->and($history[0]['continue_url'])->toBe(route('user.courses.continue', $fixture['assignment']))
        ->and($history[0]['certificate_url'])->toBeNull();
});

test('learner evidence remains assignment specific after entitlement loss and Course retirement', function () {
    $fixture = learnerEvidenceFixture();
    $fixture['package']->courses()->detach($fixture['course']->id);
    $fixture['subscription']->forceFill(['status' => 'paused'])->save();
    app(CourseRetirementService::class)->retire($fixture['platform'], $fixture['course'], 'Digantikan oleh materi baru.');

    $readModel = app(LearnerEvidenceReadModel::class);
    $certificates = $readModel->certificates($fixture['learner'])['certificates']['data'];
    $history = $readModel->history($fixture['learner'])['history']['data'];

    expect($certificates)->toHaveCount(1)
        ->and($certificates[0]['course_title'])->toBe('Course Bukti Historis')
        ->and($certificates[0]['course_version'])->toBe('v1')
        ->and($certificates[0]['view_url'])->toContain('/me/courses/'.$fixture['assignment']->id.'/certificate')
        ->and($history)->toHaveCount(1)
        ->and($history[0]['course_title'])->toBe('Course Bukti Historis')
        ->and($history[0]['course_version'])->toBe('v1')
        ->and($history[0]['status_label'])->toBe('Selesai')
        ->and($history[0]['certificate_url'])->not->toBeNull();
});

test('learner evidence rejects an inactive learner and the wrong role', function (array $attributes) {
    $user = User::factory()->create($attributes);

    expect(fn () => app(LearnerEvidenceReadModel::class)->history($user))
        ->toThrow(HttpException::class);
})->with([
    'inactive learner' => [['role' => UserRole::User, 'is_active' => false]],
    'Tenant Admin' => [['role' => UserRole::TenantAdmin]],
]);

test('cross-tenant evidence is excluded and certificate RLS remains learner scoped', function () {
    $fixture = learnerEvidenceFixture();
    $foreign = learnerEvidenceFixture();
    $readModel = app(LearnerEvidenceReadModel::class);
    $certificates = $readModel->certificates($fixture['learner'])['certificates']['data'];
    $history = $readModel->history($fixture['learner'])['history']['data'];
    $policy = DB::selectOne(<<<'SQL'
        SELECT qual
        FROM pg_policies
        WHERE schemaname = 'public'
          AND tablename = 'course_certificates'
          AND policyname = 'course_certificates_select'
        SQL);

    expect(CourseCertificate::count())->toBe(2)
        ->and($certificates)->toHaveCount(1)
        ->and($history)->toHaveCount(1)
        ->and($certificates[0]['course_title'])->toBe('Course Bukti Historis')
        ->and($foreign['learner']->tenant_id)->not->toBe($fixture['learner']->tenant_id)
        ->and($policy->qual)->toContain("current_setting('app.tenant_id'", "current_setting('app.user_id'");
});
