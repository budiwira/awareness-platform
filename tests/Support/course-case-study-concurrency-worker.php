<?php

use App\Models\CourseAssignment;
use App\Models\User;
use App\Services\CourseCaseStudySubmissionService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$learnerId, $assignmentId, $itemId, $decisionsJson, $readyPath, $applicationName] = array_slice($argv, 1);

try {
    DB::statement("SELECT set_config('application_name', ?, false)", [$applicationName]);
    $learner = User::query()->findOrFail((int) $learnerId);
    $assignment = CourseAssignment::query()->findOrFail((int) $assignmentId);
    $decisions = json_decode($decisionsJson, true, flags: JSON_THROW_ON_ERROR);
    file_put_contents($readyPath, 'ready');
    $result = app(CourseCaseStudySubmissionService::class)->submit($learner, $assignment, (int) $itemId, $decisions);

    echo json_encode(['status' => 'ok', 'submission_id' => $result['submission_id'], 'score' => $result['score']], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode(['status' => 'error', 'type' => $exception::class, 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR));
    exit(1);
}
