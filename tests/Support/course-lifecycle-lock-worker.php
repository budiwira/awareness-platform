<?php

use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\User;
use App\Services\AwarenessTaxonomyService;
use App\Services\CourseAssignmentService;
use App\Services\CourseDraftService;
use App\Services\CourseLifecycleLock;
use App\Services\CourseMediaService;
use App\Services\CoursePublicationService;
use App\Services\CourseRetirementService;
use App\Services\CurriculumOrderingService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'course-lifecycle-env-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create a temporary environment file for the Course lifecycle worker.');
}
$app->useEnvironmentPath(dirname($environmentFile));
$app->loadEnvironmentFrom(basename($environmentFile));
try {
    $app->make(Kernel::class)->bootstrap();
} finally {
    unlink($environmentFile);
}

try {
    CourseTestDatabaseIdentity::assert(requireApplicationRole: true);
} catch (Throwable $exception) {
    fwrite(STDERR, "Course lifecycle workers require the application and owner roles on awareness_course_testing.\n");
    exit(1);
}

[$operation, $tenantId, $actorId, $role, $fixtureJson, $argumentsJson, $readyPath, $applicationName, $releasePath] = array_slice($argv, 1);
$fixture = json_decode($fixtureJson, true, flags: JSON_THROW_ON_ERROR);
$arguments = json_decode($argumentsJson, true, flags: JSON_THROW_ON_ERROR);

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)", [
        $applicationName, $tenantId, $actorId, $role,
    ]);
    $actor = User::query()->findOrFail((int) $actorId);

    $result = match ($operation) {
        'assignment' => (function () use ($actor, $fixture, $readyPath): array {
            file_put_contents($readyPath, 'ready');
            $assignment = app(CourseAssignmentService::class)->create($actor, (int) $fixture['learnerId'], (int) $fixture['courseId']);

            return ['status' => 'ok', 'assignment_id' => $assignment->id];
        })(),
        'retire' => (function () use ($actor, $fixture, $arguments, $readyPath): array {
            file_put_contents($readyPath, 'ready');
            $course = Course::query()->findOrFail((int) $fixture['courseId']);
            $retired = app(CourseRetirementService::class)->retire(
                $actor,
                $course,
                (string) ($arguments['reason'] ?? 'Retirement race test.'),
            );

            return ['status' => 'ok', 'retired_at' => $retired->retired_at?->toIso8601String()];
        })(),
        'publish' => (function () use ($actor, $fixture, $arguments, $readyPath): array {
            file_put_contents($readyPath, 'ready');
            $version = CourseVersion::query()->findOrFail((int) $arguments['version_id']);
            $published = app(CoursePublicationService::class)->publish(
                $actor,
                Course::query()->findOrFail((int) $fixture['courseId']),
                $version,
            );

            return ['status' => 'ok', 'version_id' => $published->id];
        })(),
        'awareness-sync' => (function () use ($actor, $fixture, $arguments, $readyPath): array {
            file_put_contents($readyPath, 'ready');
            $version = app(AwarenessTaxonomyService::class)->syncVersion(
                $actor,
                Course::query()->findOrFail((int) $fixture['courseId']),
                (int) $arguments['version_id'],
                array_map('intval', $arguments['topic_ids']),
                array_map('intval', $arguments['audience_ids']),
            );

            return [
                'status' => 'ok',
                'version_id' => $version->id,
                'topic_ids' => $version->awarenessTopics->pluck('id')->sort()->values()->all(),
                'audience_ids' => $version->awarenessAudiences->pluck('id')->sort()->values()->all(),
            ];
        })(),
        'draft' => (function () use ($actor, $fixture, $readyPath): array {
            file_put_contents($readyPath, 'ready');
            $draft = app(CourseDraftService::class)->getOrCreateDraft(
                $actor,
                Course::query()->findOrFail((int) $fixture['courseId']),
            );

            return ['status' => 'ok', 'version_id' => $draft->id];
        })(),
        'reorder-modules' => (function () use ($actor, $fixture, $arguments, $readyPath): array {
            file_put_contents($readyPath, 'ready');
            $changed = app(CurriculumOrderingService::class)->reorderModulesForCourse(
                $actor,
                Course::query()->findOrFail((int) $fixture['courseId']),
                array_map('intval', $arguments['module_ids']),
            );

            return ['status' => 'ok', 'changed' => $changed];
        })(),
        'media-upload' => (function () use ($actor, $fixture, $arguments, $readyPath): array {
            file_put_contents($readyPath, 'ready');
            $asset = app(CourseMediaService::class)->upload(
                $actor,
                Course::query()->findOrFail((int) $fixture['courseId']),
                (int) $arguments['version_id'],
                (string) $arguments['kind'],
                new UploadedFile(
                    (string) $arguments['path'],
                    (string) $arguments['original_name'],
                    (string) $arguments['mime_type'],
                    UPLOAD_ERR_OK,
                    true,
                ),
            );

            return ['status' => 'ok', 'asset_id' => $asset->id, 'storage_key' => $asset->storage_key];
        })(),
        'platform-lifecycle' => (function () use ($actor, $fixture, $readyPath, $releasePath, $applicationName): array {
            DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', '', false), set_config('app.user_id', ?, false), set_config('app.role', 'super_admin', false)", [
                $applicationName, (string) $actor->id,
            ]);

            DB::transaction(function () use ($actor, $fixture, $readyPath, $releasePath): void {
                app(CourseLifecycleLock::class)->lock((int) $fixture['courseId']);
                $course = Course::query()->whereKey($fixture['courseId'])->lockForUpdate()->firstOrFail();
                $course->forceFill([
                    'retired_at' => now(),
                    'retired_by' => $actor->id,
                    'retirement_reason' => 'Controlled lifecycle lock test.',
                ])->save();
                file_put_contents($readyPath, 'locked');
                waitForReleaseSignal($releasePath);
            });

            return ['status' => 'ok'];
        })(),
        'hold-lock', 'lock-once', 'rollback-lock' => (function () use ($operation, $fixture, $arguments, $readyPath, $releasePath): array {
            $connectionName = ($arguments['connection'] ?? 'runtime') === 'owner' ? 'pgsql_owner' : 'pgsql';
            config(['database.default' => $connectionName]);

            if ($operation === 'rollback-lock') {
                try {
                    DB::connection()->transaction(function () use ($fixture): never {
                        app(CourseLifecycleLock::class)->lock((int) $fixture['courseId']);
                        throw new RuntimeException('intentional lifecycle lock rollback');
                    });
                } catch (RuntimeException $exception) {
                    if ($exception->getMessage() !== 'intentional lifecycle lock rollback') {
                        throw $exception;
                    }
                }

                return ['status' => 'rolled_back'];
            }

            DB::connection()->transaction(function () use ($fixture, $operation, $readyPath, $releasePath): void {
                app(CourseLifecycleLock::class)->lock((int) $fixture['courseId']);
                file_put_contents($readyPath, 'locked');
                if ($operation === 'hold-lock') {
                    waitForReleaseSignal($releasePath);
                }
            });

            return ['status' => 'ok'];
        })(),
        'security-probe' => (function () use ($actor, $fixture, $arguments): array {
            $courseId = (int) $fixture['courseId'];
            $foreignCourseId = (int) $arguments['foreign_course_id'];
            $lockCourseId = (int) ($arguments['lock_course_id'] ?? $courseId);

            return DB::transaction(function () use ($courseId, $foreignCourseId, $lockCourseId, $actor): array {
                app(CourseLifecycleLock::class)->lock($lockCourseId);
                $visibleOwnCourse = Course::query()->whereKey($courseId)->exists();
                $visibleForeignCourse = Course::query()->whereKey($foreignCourseId)->exists();
                $updates = DB::update(
                    'UPDATE courses SET retired_at = ?, retired_by = ?, retirement_reason = ? WHERE id = ?',
                    [now(), $actor->id, 'Denied RLS probe.', $courseId],
                );

                return [
                    'status' => 'ok',
                    'visible_own_course' => $visibleOwnCourse,
                    'visible_foreign_course' => $visibleForeignCourse,
                    'updated_rows' => $updates,
                    'locked_course_id' => $lockCourseId,
                    'table_update_privilege' => DB::scalar("SELECT has_table_privilege(current_user, 'public.courses', 'UPDATE')"),
                    'advisory_execute_privilege' => DB::scalar("SELECT has_function_privilege(current_user, 'pg_catalog.pg_advisory_xact_lock(integer,integer)', 'EXECUTE')"),
                ];
            });
        })(),
        default => throw new InvalidArgumentException("Unknown Course lifecycle worker operation [{$operation}]."),
    };

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (ValidationException|ModelNotFoundException $exception) {
    echo json_encode(['status' => 'conflict', 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'status' => 'error', 'type' => $exception::class, 'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
    exit(1);
}

function waitForReleaseSignal(string $releasePath): void
{
    $deadline = microtime(true) + 20;
    while (! is_file($releasePath) && microtime(true) < $deadline) {
        usleep(20_000);
    }

    if (! is_file($releasePath)) {
        throw new RuntimeException('Timed out waiting for the Course lifecycle worker release signal.');
    }
}
