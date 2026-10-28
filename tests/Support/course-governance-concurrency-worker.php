<?php

use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\User;
use App\Services\CourseGovernanceService;
use App\Services\CoursePublicationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'course-governance-env-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create governance worker environment.');
}
$app->useEnvironmentPath(dirname($environmentFile));
$app->loadEnvironmentFrom(basename($environmentFile));
try {
    $app->make(Kernel::class)->bootstrap();
} finally {
    unlink($environmentFile);
}
CourseTestDatabaseIdentity::assert(requireApplicationRole: true);

[$operation, $actorId, $courseId, $versionId, $readyPath, $releasePath, $applicationName] = array_slice($argv, 1);
DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', '', false), set_config('app.user_id', ?, false), set_config('app.role', 'super_admin', false)", [$applicationName, $actorId]);
file_put_contents($readyPath, 'ready');
$deadline = microtime(true) + 20;
while (! is_file($releasePath) && microtime(true) < $deadline) {
    usleep(20_000);
}
if (! is_file($releasePath)) {
    throw new RuntimeException('Governance concurrency release timed out.');
}

try {
    $actor = User::query()->findOrFail((int) $actorId);
    $course = Course::query()->findOrFail((int) $courseId);
    $version = CourseVersion::query()->findOrFail((int) $versionId);
    $result = match ($operation) {
        'update' => app(CourseGovernanceService::class)->update($actor, $course, $version->id, [
            'content_owner_id' => $actor->id,
            'last_reviewed_on' => today()->subDay()->toDateString(),
            'review_due_on' => today()->addYears(2)->toDateString(),
            'references' => [['label' => 'Concurrent updated policy', 'url' => 'https://example.test/policy']],
        ]),
        'publish' => app(CoursePublicationService::class)->publish($actor, $course, $version),
        default => throw new InvalidArgumentException('Unknown governance operation.'),
    };
    echo json_encode(['status' => 'ok', 'state' => $result->state], JSON_THROW_ON_ERROR);
} catch (ValidationException|ModelNotFoundException $exception) {
    echo json_encode(['status' => 'conflict', 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
}
