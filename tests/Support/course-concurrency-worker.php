<?php

use App\Models\CourseAssignment;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\CourseAssignmentService;
use App\Services\CourseCompletionService;
use App\Services\CourseQuizAttemptGrantService;
use App\Services\CourseQuizRuntimeService;
use App\Services\CourseVideoPlaybackService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\CourseTestDatabaseIdentity;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$environmentFile = tempnam(sys_get_temp_dir(), 'course-worker-env-');
if ($environmentFile === false) {
    throw new RuntimeException('Unable to create a temporary environment file for the Course concurrency worker.');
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
    fwrite(STDERR, "Course concurrency workers require the approved isolated Course test database.\n");
    exit(1);
}

[$operation, $tenantId, $actorId, $role, $fixtureJson, $argumentsJson, $readyPath, $applicationName] = array_slice($argv, 1);
$fixture = json_decode($fixtureJson, true, flags: JSON_THROW_ON_ERROR);
$arguments = json_decode($argumentsJson, true, flags: JSON_THROW_ON_ERROR);

try {
    DB::statement("SELECT set_config('application_name', ?, false), set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', ?, false)", [
        $applicationName, $tenantId, $actorId, $role,
    ]);
    $actor = User::query()->findOrFail((int) $actorId);
    file_put_contents($readyPath, 'ready');

    if ($operation === 'video-event'
        && ! DB::table('course_video_playback_sessions')
            ->where('id', $arguments['session_id'])
            ->where('tenant_id', $tenantId)
            ->where('course_assignment_id', $fixture['assignmentId'])
            ->where('learning_item_id', $arguments['item_id'])
            ->exists()) {
        $context = DB::selectOne("SELECT current_setting('app.tenant_id', true) AS tenant_id, current_setting('app.user_id', true) AS user_id, current_setting('app.role', true) AS role");
        throw new RuntimeException('The application role cannot see the committed playback session under its tenant context: '
            .json_encode(['context' => $context, 'session_id' => $arguments['session_id']], JSON_THROW_ON_ERROR));
    }

    $result = match ($operation) {
        'assignment' => (function () use ($actor, $fixture): array {
            $assignment = app(CourseAssignmentService::class)->create($actor, (int) $fixture['learnerId'], (int) $fixture['courseId']);

            return ['status' => 'ok', 'assignment_id' => $assignment->id];
        })(),
        'complete-article' => (function () use ($actor, $fixture, $arguments): array {
            app(CourseCompletionService::class)->completeArticle(
                $actor,
                CourseAssignment::query()->findOrFail((int) $fixture['assignmentId']),
                (int) $arguments['item_id'],
            );
            $certificate = CourseAssignment::query()->findOrFail((int) $fixture['assignmentId'])->certificate()->firstOrFail();

            return ['status' => 'ok', 'certificate_id' => $certificate->id, 'verification_code' => $certificate->verification_code];
        })(),
        'quiz-start' => (function () use ($actor, $fixture, $arguments): array {
            $attempt = app(CourseQuizRuntimeService::class)->start(
                $actor,
                CourseAssignment::query()->findOrFail((int) $fixture['assignmentId']),
                (int) $arguments['item_id'],
            );

            return [
                'status' => 'ok', 'attempt_id' => $attempt['attempt_id'],
                'attempt_number' => $attempt['attempt_number'],
                'question_order' => array_column($attempt['questions'], 'id'),
                'option_orders' => array_map(fn (array $question): array => $question['options'], $attempt['questions']),
            ];
        })(),
        'quiz-submit' => (function () use ($actor, $fixture, $arguments): array {
            $result = app(CourseQuizRuntimeService::class)->submit(
                $actor,
                CourseAssignment::query()->findOrFail((int) $fixture['assignmentId']),
                (int) $arguments['item_id'],
                QuizAttempt::query()->findOrFail((int) $arguments['attempt_id']),
                $arguments['answers'],
            );

            return [...$result, 'worker_status' => 'ok'];
        })(),
        'quiz-grant' => (function () use ($actor, $fixture, $arguments): array {
            $grant = app(CourseQuizAttemptGrantService::class)->grant(
                $actor,
                CourseAssignment::query()->findOrFail((int) $fixture['assignmentId']),
                (int) $arguments['item_id'],
                (string) $arguments['reason'],
            );

            return ['status' => 'ok', 'grant_id' => $grant->id];
        })(),
        'video-event' => (function () use ($actor, $fixture, $arguments): array {
            $result = app(CourseVideoPlaybackService::class)->recordEvent(
                $actor,
                CourseAssignment::query()->findOrFail((int) $fixture['assignmentId']),
                (int) $arguments['item_id'],
                (string) $arguments['session_id'],
                [
                    'sequence' => (int) $arguments['sequence'],
                    'from_seconds' => (float) $arguments['from_seconds'],
                    'to_seconds' => (float) $arguments['to_seconds'],
                    'client_elapsed_ms' => (int) $arguments['client_elapsed_ms'],
                    'player_state' => (string) $arguments['player_state'],
                ],
            );

            return ['status' => 'ok', ...$result];
        })(),
        'video-session' => (function () use ($actor, $fixture, $arguments): array {
            $assignmentId = (int) ($arguments['assignment_id'] ?? $fixture['assignmentId']);
            $session = app(CourseVideoPlaybackService::class)->createSession(
                $actor,
                CourseAssignment::query()->findOrFail($assignmentId),
                (int) $arguments['item_id'],
            );

            return ['status' => 'ok', 'session_id' => $session->id];
        })(),
        default => throw new InvalidArgumentException("Unknown operation [{$operation}]."),
    };

    echo json_encode($result, JSON_THROW_ON_ERROR);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 'conflict', 'message' => $exception->getMessage()], JSON_THROW_ON_ERROR);
} catch (HttpException $exception) {
    echo json_encode([
        'status' => in_array($exception->getStatusCode(), [409, 422], true) ? 'conflict' : 'forbidden',
        'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, json_encode([
        'status' => 'error', 'type' => $exception::class, 'message' => $exception->getMessage(),
    ], JSON_THROW_ON_ERROR));
    exit(1);
}
