<?php

namespace App\Services;

use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseCaseStudyContent;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\QuizPlacement;
use App\Models\User;
use App\Models\VideoContent;
use App\Support\Course\VideoTelemetryEvaluation;
use App\Support\Course\WatchedRangeSet;
use App\Support\Scoring\ScoringCalculator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CoursePreviewRuntimeService
{
    public function __construct(
        private readonly CoursePreviewTokenService $tokens,
        private readonly CourseSequentialAccessService $sequential,
        private readonly ScoringCalculator $calculator,
    ) {}

    public function version(User $actor, Course $course, int $versionId): CourseVersion
    {
        Gate::forUser($actor)->authorize('view', $course);
        $version = CourseVersion::query()->whereKey($versionId)->where('course_id', $course->id)->firstOrFail();
        abort_unless(
            $version->state === 'published'
            || ($version->state === 'draft' && (int) $course->current_draft_version_id === $version->id),
            404,
        );

        return $version;
    }

    /** @return array{runtime: array<string, mixed>, preview_state: string} */
    public function fresh(User $actor, Course $course, CourseVersion $version, ?int $itemId = null): array
    {
        return $this->project($actor, $course, $version, $this->tokens->fresh($actor, $course, $version), $itemId);
    }

    /** @return array{runtime: array<string, mixed>, preview_state: string} */
    public function view(User $actor, Course $course, CourseVersion $version, string $token, ?int $itemId): array
    {
        return $this->project($actor, $course, $version, $this->state($token, $actor, $course, $version), $itemId);
    }

    /** @return array{runtime: array<string, mixed>, preview_state: string} */
    public function completeArticle(User $actor, Course $course, CourseVersion $version, string $token, int $itemId): array
    {
        $state = $this->state($token, $actor, $course, $version);
        $itemState = $this->itemState($version, $state, $itemId);
        abort_unless($itemState['accessible'], 403, 'Item Course masih terkunci.');
        abort_unless($itemState['item']->type === 'article', 422, 'Item Course bukan Article.');
        $state['completed_item_ids'][] = $itemId;
        $state['completed_item_ids'] = array_values(array_unique($state['completed_item_ids']));

        return $this->project($actor, $course, $version, $state, $itemId);
    }

    /** @return array{session_id: string, expires_at: string, heartbeat_seconds: int, preview_state: string} */
    public function startVideo(User $actor, Course $course, CourseVersion $version, string $token, int $itemId): array
    {
        $state = $this->state($token, $actor, $course, $version);
        $video = $this->privateVideo($version, $state, $itemId);
        abort_if($video->duration_seconds <= 0, 422, 'Durasi Video tidak valid.');
        $sessionId = (string) Str::uuid();
        $expiresAt = now()->addSeconds((int) config('course_video.session_idle_seconds'));
        $state['videos'][(string) $itemId] = [
            'session_id' => $sessionId,
            'sequence' => 0,
            'last_position_ms' => null,
            'last_client_elapsed_ms' => null,
            'last_server_at' => null,
            'expires_at' => $expiresAt->timestamp,
            'ranges' => [],
        ];

        return [
            'session_id' => $sessionId,
            'expires_at' => $expiresAt->toIso8601String(),
            'heartbeat_seconds' => (int) config('course_video.heartbeat_seconds'),
            'preview_state' => $this->tokens->encrypt($state),
        ];
    }

    /**
     * @param  array{session_id: string, sequence: int, from_seconds: float|int, to_seconds: float|int, client_elapsed_ms: int, player_state: string}  $event
     * @return array{accepted: bool, credited: bool, covered_duration_ms: int, coverage_percent: float, completed: bool, preview_state: string}
     */
    public function recordVideo(User $actor, Course $course, CourseVersion $version, string $token, int $itemId, array $event): array
    {
        $state = $this->state($token, $actor, $course, $version);
        $video = $this->privateVideo($version, $state, $itemId);
        $durationMs = $video->duration_seconds * 1000;
        $key = (string) $itemId;
        $session = $state['videos'][$key] ?? null;
        abort_unless(is_array($session) && hash_equals((string) ($session['session_id'] ?? ''), $event['session_id']), 404);
        abort_if(! is_int($session['expires_at'] ?? null) || $session['expires_at'] <= now()->timestamp, 410, 'Sesi Preview Video telah kedaluwarsa.');
        if ($event['sequence'] <= (int) ($session['sequence'] ?? 0)) {
            return [...$this->videoResult($session['ranges'] ?? [], $durationMs, false, false), 'preview_state' => $token];
        }

        $fromMs = $this->secondsToMilliseconds($event['from_seconds'], $durationMs);
        $toMs = $this->secondsToMilliseconds($event['to_seconds'], $durationMs);
        $nowMs = ((int) now()->format('U') * 1000) + (int) now()->format('v');
        $credited = VideoTelemetryEvaluation::mayCredit(
            $event['player_state'],
            $event['client_elapsed_ms'],
            $fromMs,
            $toMs,
            is_int($session['last_position_ms'] ?? null) ? $session['last_position_ms'] : null,
            is_int($session['last_client_elapsed_ms'] ?? null) ? $session['last_client_elapsed_ms'] : null,
            is_int($session['last_server_at'] ?? null) ? $session['last_server_at'] : null,
            $nowMs,
        );
        $ranges = $this->validRanges($session['ranges'] ?? [], $durationMs);
        if ($credited) {
            $ranges = WatchedRangeSet::add($ranges, $fromMs, $toMs, $durationMs);
            if (count($ranges) > (int) config('course_preview.max_video_ranges')) {
                throw ValidationException::withMessages(['preview_state' => 'Telemetry Preview terlalu besar. Reset Preview untuk melanjutkan.']);
            }
        }
        $session = [
            ...$session,
            'sequence' => $event['sequence'],
            'last_position_ms' => $toMs,
            'last_client_elapsed_ms' => $event['client_elapsed_ms'],
            'last_server_at' => $nowMs,
            'expires_at' => now()->addSeconds((int) config('course_video.session_idle_seconds'))->timestamp,
            'ranges' => $ranges,
        ];
        $completed = WatchedRangeSet::coverage($ranges) * 100 >= $durationMs * (int) config('course_video.completion_percent');
        if ($completed) {
            $state['completed_item_ids'][] = $itemId;
            $state['completed_item_ids'] = array_values(array_unique($state['completed_item_ids']));
            unset($state['videos'][$key]);
        } else {
            $state['videos'][$key] = $session;
        }

        return [
            ...$this->videoResult($ranges, $durationMs, true, $credited),
            'preview_state' => $this->tokens->encrypt($state),
        ];
    }

    /** @return array{attempt_id: string, attempt_number: int, started_at: string, deadline_at: string|null, questions: array<int, array<string, mixed>>, preview_state: string} */
    public function startQuiz(User $actor, Course $course, CourseVersion $version, string $token, int $itemId): array
    {
        $state = $this->state($token, $actor, $course, $version);
        [$item, $placement] = $this->quizContext($version, $state, $itemId);
        abort_if(in_array($itemId, $state['completed_item_ids'], true), 422, 'Quiz Preview ini sudah lulus.');
        abort_if(($state['needs_attention_item_id'] ?? null) === $itemId, 422, 'Quiz Preview memerlukan Reset Preview.');
        $quizState = is_array($state['quizzes'][(string) $itemId] ?? null) ? $state['quizzes'][(string) $itemId] : [];
        if (is_array($quizState['active'] ?? null)) {
            return [...$this->quizAttemptProjection($placement, $quizState['active']), 'preview_state' => $token];
        }
        $used = (int) ($quizState['attempts_used'] ?? 0);
        abort_if($used >= $placement->base_attempt_limit, 422, 'Batas attempt Quiz Preview telah habis.');
        $questions = $placement->quiz->questions()->get();
        abort_if($questions->isEmpty(), 422, 'Quiz belum memiliki pertanyaan.');
        $questionOrder = $questions->pluck('id')->shuffle()->values()->all();
        $optionOrders = [];
        foreach ($questions as $question) {
            $indices = range(0, count($question->options) - 1);
            shuffle($indices);
            $optionOrders[(string) $question->id] = $indices;
        }
        $startedAt = now();
        $active = [
            'attempt_id' => (string) Str::uuid(),
            'attempt_number' => $used + 1,
            'started_at' => $startedAt->timestamp,
            'deadline_at' => $placement->quiz->duration_minutes ? $startedAt->copy()->addMinutes($placement->quiz->duration_minutes)->timestamp : null,
            'question_order' => $questionOrder,
            'option_orders' => $optionOrders,
        ];
        $state['quizzes'][(string) $itemId] = [...$quizState, 'attempts_used' => $used + 1, 'active' => $active];

        return [...$this->quizAttemptProjection($placement, $active), 'preview_state' => $this->tokens->encrypt($state)];
    }

    /** @param array<int|string, mixed> $answers
     * @return array<string, mixed>
     */
    public function submitQuiz(User $actor, Course $course, CourseVersion $version, string $token, int $itemId, array $answers): array
    {
        $state = $this->state($token, $actor, $course, $version);
        [$item, $placement] = $this->quizContext($version, $state, $itemId);
        $key = (string) $itemId;
        $quizState = is_array($state['quizzes'][$key] ?? null) ? $state['quizzes'][$key] : [];
        $active = $quizState['active'] ?? null;
        abort_unless(is_array($active), 422, 'Attempt Quiz Preview tidak aktif.');
        abort_if(is_int($active['deadline_at'] ?? null) && $active['deadline_at'] <= now()->timestamp, 422, 'Attempt Quiz Preview telah kedaluwarsa.');
        $questions = $placement->quiz->questions()->get();
        $allowedQuestionIds = $questions->pluck('id')->map(fn ($id): string => (string) $id)->all();
        foreach ($answers as $questionId => $answer) {
            abort_unless(in_array((string) $questionId, $allowedQuestionIds, true) && ($answer === null || is_int($answer)), 422, 'Jawaban Quiz Preview tidak valid.');
        }
        $scoring = $this->calculator->quiz($questions, $answers, $active['option_orders'] ?? [], $placement->quiz->passing_score);
        unset($quizState['active']);
        $remaining = max(0, $placement->base_attempt_limit - (int) ($quizState['attempts_used'] ?? 0));
        if ($scoring['passed']) {
            $state['completed_item_ids'][] = $itemId;
            $state['completed_item_ids'] = array_values(array_unique($state['completed_item_ids']));
            $quizState['passed'] = [
                'attempt_id' => $active['attempt_id'],
                'score' => $scoring['score'],
                'answers' => $answers,
                'question_order' => $active['question_order'],
                'option_orders' => $active['option_orders'],
            ];
        } elseif ($item->is_required && $remaining === 0) {
            $state['needs_attention_item_id'] = $itemId;
        }
        $state['quizzes'][$key] = $quizState;
        $nextToken = $this->tokens->encrypt($state);

        return [
            'attempt_id' => $active['attempt_id'],
            'status' => 'submitted',
            'score' => $scoring['score'],
            'passed' => $scoring['passed'],
            'attempts_used' => (int) ($quizState['attempts_used'] ?? 0),
            'attempt_limit' => $placement->base_attempt_limit,
            'attempts_remaining' => $remaining,
            'preview_status' => ($state['needs_attention_item_id'] ?? null) === $itemId ? 'needs_attention' : 'in_progress',
            'review_allowed' => $scoring['passed'],
            'message' => $scoring['passed']
                ? 'Quiz lulus. Item Preview telah selesai.'
                : (($state['needs_attention_item_id'] ?? null) === $itemId
                    ? 'Batas attempt telah habis. Dalam assignment nyata, Admin Organisasi perlu memberi satu attempt tambahan.'
                    : 'Quiz belum lulus. Anda dapat mencoba kembali.'),
            'preview_state' => $nextToken,
        ];
    }

    /** @return array<string, mixed> */
    public function quizReview(User $actor, Course $course, CourseVersion $version, string $token, int $itemId): array
    {
        $state = $this->state($token, $actor, $course, $version);
        [, $placement] = $this->quizContext($version, $state, $itemId, true);
        $passed = $state['quizzes'][(string) $itemId]['passed'] ?? null;
        abort_unless(is_array($passed), 403, 'Review jawaban hanya tersedia setelah Preview lulus.');
        $questions = $placement->quiz->questions->keyBy('id');
        $review = [];
        foreach ($passed['question_order'] ?? [] as $questionId) {
            $question = $questions->get($questionId);
            if ($question === null) {
                continue;
            }
            $order = $passed['option_orders'][(string) $questionId] ?? [];
            $displayed = $passed['answers'][$questionId] ?? $passed['answers'][(string) $questionId] ?? null;
            $original = $displayed !== null && isset($order[$displayed]) ? $order[$displayed] : null;
            $review[] = [
                'question' => $question->question,
                'options' => $question->options,
                'submitted_answer_index' => $original,
                'correct_index' => $question->correct_index,
                'correct' => $original === $question->correct_index,
                'explanation' => $question->explanation,
            ];
        }

        return ['attempt_id' => $passed['attempt_id'], 'score' => $passed['score'], 'passed' => true, 'questions' => $review, 'preview_state' => $token];
    }

    /**
     * @param  array<int, array{scene_id: int, selected_option_id: int}>  $decisions
     * @return array{runtime: array<string, mixed>, preview_state: string}
     */
    public function submitCaseStudy(User $actor, Course $course, CourseVersion $version, string $token, int $itemId, array $decisions): array
    {
        $state = $this->state($token, $actor, $course, $version);
        $itemState = $this->itemState($version, $state, $itemId);
        abort_unless($itemState['accessible'] || $itemState['completed'], 403, 'Item Course masih terkunci.');
        abort_unless($itemState['item']->type === 'case_study', 422, 'Item Course bukan Case Study.');

        $key = (string) $itemId;
        if (! isset($state['case_studies'][$key])) {
            $content = $this->caseStudyContent($itemId);
            $selected = $this->validateCaseStudyDecisions($content, $decisions);
            $score = (int) round($selected->sum(fn ($option): int => match ($option->quality) {
                'best' => 100,
                'acceptable' => 60,
                'poor' => 0,
                default => throw ValidationException::withMessages(['decisions' => 'Graph Case Study tidak valid.']),
            }) / $content->scenes->count());
            $state['case_studies'][$key] = [
                'score' => $score,
                'submitted_at' => now()->timestamp,
                'decisions' => array_values($decisions),
            ];
            $state['completed_item_ids'][] = $itemId;
            $state['completed_item_ids'] = array_values(array_unique($state['completed_item_ids']));
        }

        return $this->project($actor, $course, $version, $state, $itemId);
    }

    /** @return array{runtime: array<string, mixed>, preview_state: string} */
    private function project(User $actor, Course $course, CourseVersion $version, array $state, ?int $requestedItemId): array
    {
        $sequential = $this->sequential->stateForVersion($version, $state['completed_item_ids']);
        $requestedState = $requestedItemId === null ? null : $sequential['items']->first(fn (array $entry): bool => $entry['item']->id === $requestedItemId);
        if ($requestedItemId !== null) {
            abort_if($requestedState === null, 404);
            abort_unless($requestedState['accessible'], 403, 'Item Course masih terkunci.');
        }
        $itemsByModule = $sequential['items']->groupBy(fn (array $entry): int => $entry['item']->course_module_id);
        $modules = $version->modules()->get()->map(fn ($module): array => [
            'id' => $module->id,
            'title' => $module->title,
            'description' => $module->description,
            'position' => $module->position,
            'items' => $itemsByModule->get($module->id, collect())->map(fn (array $entry): array => $this->itemProjection($version, $state, $entry))->values()->all(),
        ])->all();
        $requestedItem = null;
        $navigation = ['previous' => null, 'next' => null];
        if ($requestedState !== null) {
            $item = $requestedState['item'];
            $requestedItem = $this->itemProjection($version, $state, $requestedState);
            if ($item->type === 'article') {
                $requestedItem['content_html'] = ArticleContent::query()->where('learning_item_id', $item->id)->value('content_html');
            } elseif ($item->type === 'video') {
                $requestedItem['video'] = $this->videoProjection($state, $item);
            } elseif ($item->type === 'quiz') {
                $requestedItem['quiz'] = $this->quizState($state, $item);
            } elseif ($item->type === 'case_study') {
                $requestedItem['case_study'] = $this->caseStudyProjection($state, $item);
            }
            $ordered = $sequential['items']->values();
            $index = $ordered->search(fn (array $entry): bool => $entry['item']->id === $item->id);
            if ($index !== false) {
                $previous = $ordered->slice(0, $index)->reverse()->first(fn (array $entry): bool => $entry['accessible']);
                $next = $ordered->slice($index + 1)->first(fn (array $entry): bool => $entry['accessible']);
                $navigation = [
                    'previous' => $previous ? ['item_id' => $previous['item']->id, 'title' => $previous['item']->title] : null,
                    'next' => $next ? ['item_id' => $next['item']->id, 'title' => $next['item']->title] : null,
                ];
            }
        }
        $required = $sequential['items']->where(fn (array $entry): bool => $entry['item']->is_required);
        $optional = $sequential['items']->where(fn (array $entry): bool => ! $entry['item']->is_required);
        $requiredCompleted = $required->where('completed', true)->count();

        return [
            'runtime' => [
                'preview' => [
                    'course_id' => $course->id,
                    'course_version_id' => $version->id,
                    'version_number' => $version->version_number,
                    'version_state' => $version->state,
                    'expires_at' => date(DATE_ATOM, $state['expires_at']),
                    'has_progress' => $state['completed_item_ids'] !== [] || $state['videos'] !== [] || $state['quizzes'] !== [] || $state['case_studies'] !== [],
                    'needs_attention' => $state['needs_attention_item_id'] !== null,
                    'exit_url' => route('platform.courses.show', $course),
                ],
                'course' => [
                    'title' => $version->title,
                    'description' => $version->description,
                    'learning_objectives' => $version->learning_objectives,
                    'estimated_duration_minutes' => $version->estimated_duration_minutes,
                    'version_number' => $version->version_number,
                ],
                'learner_name' => $actor->name,
                'progress' => [
                    'required_completed' => $requiredCompleted,
                    'required_total' => $required->count(),
                    'percentage' => $required->isEmpty() ? 100 : (int) round(($requiredCompleted / $required->count()) * 100),
                    'optional_completed' => $optional->where('completed', true)->count(),
                    'optional_total' => $optional->count(),
                ],
                'modules' => $modules,
                'continue_learning' => $sequential['continue_item'] ? ['item_id' => $sequential['continue_item']->id, 'title' => $sequential['continue_item']->title] : null,
                'required_complete' => $sequential['complete'],
                'navigation' => $navigation,
                'requested_item' => $requestedItem,
            ],
            'preview_state' => $this->tokens->encrypt($state),
        ];
    }

    /** @param array<string, mixed> $state
     * @param  array{item: LearningItem, completed: bool, accessible: bool, locked: bool, current: bool}  $entry
     * @return array<string, mixed>
     */
    private function itemProjection(CourseVersion $version, array $state, array $entry): array
    {
        $projection = [
            'id' => $entry['item']->id,
            'type' => $entry['item']->type,
            'title' => $entry['item']->title,
            'position' => $entry['item']->position,
            'estimated_duration_seconds' => $entry['item']->estimated_duration_seconds,
            'required' => $entry['item']->is_required,
            'completed' => $entry['completed'],
            'accessible' => $entry['accessible'],
            'locked' => $entry['locked'],
            'current' => $entry['current'],
        ];
        if ($entry['item']->type === 'quiz' && $entry['accessible']) {
            $projection['quiz_state'] = $this->quizState($state, $entry['item'])['status'];
        }

        return $projection;
    }

    /** @return array<string, mixed> */
    private function videoProjection(array $state, LearningItem $item): array
    {
        $video = VideoContent::query()->with(['captionTracks' => fn ($query) => $query->orderByDesc('is_default')->orderBy('language_code')])->whereKey($item->id)->firstOrFail();
        $ranges = $this->validRanges($state['videos'][(string) $item->id]['ranges'] ?? [], $video->duration_seconds * 1000);
        $covered = WatchedRangeSet::coverage($ranges);
        $completed = in_array($item->id, $state['completed_item_ids'], true);

        return [
            'source_type' => $video->source_type,
            'duration_seconds' => $video->duration_seconds,
            'media_url' => $video->source_type === 'private' && $video->media_asset_id !== null ? route('course-media.show', $video->media_asset_id) : null,
            'poster_url' => $video->poster_media_asset_id !== null ? route('course-media.show', $video->poster_media_asset_id) : null,
            'external_video_id' => $video->source_type === 'private' ? null : $video->external_video_id,
            'captions' => $video->captionTracks->map(fn ($caption): array => [
                'language_code' => $caption->language_code,
                'label' => $caption->label,
                'is_default' => $caption->is_default,
                'url' => $caption->source_type === 'uploaded' && $caption->media_asset_id !== null ? route('course-media.show', $caption->media_asset_id) : null,
                'provider_track_id' => $caption->source_type === 'provider' ? $caption->provider_track_id : null,
            ])->all(),
            'progress' => [
                'covered_duration_ms' => $covered,
                'coverage_percent' => $video->duration_seconds > 0 ? round(($covered / ($video->duration_seconds * 1000)) * 100, 2) : 0.0,
                'completed' => $completed,
            ],
            'telemetry_enabled' => $video->source_type === 'private' && ! $completed,
            'preview_warning' => $video->source_type !== 'private' && $item->is_required
                ? 'Video eksternal wajib ini tidak mendukung completion otoritatif dan akan memblokir publikasi.'
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function quizState(array $state, LearningItem $item): array
    {
        $placement = QuizPlacement::query()->with('quiz')->where('learning_item_id', $item->id)->firstOrFail();
        $quizState = is_array($state['quizzes'][(string) $item->id] ?? null) ? $state['quizzes'][(string) $item->id] : [];
        $used = (int) ($quizState['attempts_used'] ?? 0);
        $passed = in_array($item->id, $state['completed_item_ids'], true) && is_array($quizState['passed'] ?? null);
        $status = match (true) {
            $passed => 'passed',
            ($state['needs_attention_item_id'] ?? null) === $item->id => 'needs_attention',
            is_array($quizState['active'] ?? null) => 'in_progress',
            $used >= $placement->base_attempt_limit => 'failed_retry_unavailable',
            $used > 0 => 'failed_retry_available',
            default => 'available',
        };

        return [
            'status' => $status,
            'purpose' => $placement->purpose,
            'instructions' => $placement->learner_instructions,
            'passing_score' => $placement->quiz->passing_score,
            'duration_minutes' => $placement->quiz->duration_minutes,
            'question_count' => $placement->quiz->questions()->count(),
            'attempts_used' => $used,
            'attempt_limit' => $placement->base_attempt_limit,
            'attempts_remaining' => max(0, $placement->base_attempt_limit - $used),
            'active_attempt_id' => $quizState['active']['attempt_id'] ?? null,
            'passed_attempt_id' => $quizState['passed']['attempt_id'] ?? null,
        ];
    }

    /** @return array{0: LearningItem, 1: QuizPlacement} */
    private function quizContext(CourseVersion $version, array $state, int $itemId, bool $allowCompleted = false): array
    {
        $itemState = $this->itemState($version, $state, $itemId);
        abort_unless($itemState['accessible'] || ($allowCompleted && $itemState['completed']), 403, 'Item Course masih terkunci.');
        $item = $itemState['item'];
        abort_unless($item->type === 'quiz', 422, 'Item Course bukan Quiz.');
        $placement = QuizPlacement::query()->with('quiz.questions')->where('learning_item_id', $itemId)->firstOrFail();
        abort_unless((int) $placement->quiz->course_version_id === $version->id, 404);

        return [$item, $placement];
    }

    private function privateVideo(CourseVersion $version, array $state, int $itemId): VideoContent
    {
        $itemState = $this->itemState($version, $state, $itemId);
        abort_unless($itemState['accessible'], 403, 'Item Course masih terkunci.');
        abort_unless($itemState['item']->type === 'video', 422, 'Item bukan Video.');
        $video = VideoContent::query()->whereKey($itemId)->firstOrFail();
        abort_unless($video->source_type === 'private', 422, 'Telemetry Preview hanya tersedia untuk Video privat.');

        return $video;
    }

    /** @return array{item: LearningItem, completed: bool, accessible: bool, locked: bool, current: bool} */
    private function itemState(CourseVersion $version, array $state, int $itemId): array
    {
        $itemState = $this->sequential->stateForVersion($version, $state['completed_item_ids'])['items']->first(fn (array $entry): bool => $entry['item']->id === $itemId);
        abort_if($itemState === null, 404);

        return $itemState;
    }

    /** @return array<string, mixed> */
    private function state(string $token, User $actor, Course $course, CourseVersion $version): array
    {
        $state = $this->tokens->decrypt($token, $actor, $course, $version);
        $items = $this->sequential->stateForVersion($version, [])['items']->pluck('item')->keyBy('id');
        $validItemIds = $items->keys()->map(fn ($id): int => (int) $id)->all();
        if (collect($state['completed_item_ids'])->contains(fn (int $id): bool => ! in_array($id, $validItemIds, true))) {
            $this->invalidState();
        }
        foreach ($state['videos'] as $itemId => $session) {
            $item = $items->get((int) $itemId);
            $video = $item?->type === 'video' ? VideoContent::query()->whereKey((int) $itemId)->first() : null;
            if ($video === null || ! is_array($session)) {
                $this->invalidState();
            }
            $this->validRanges($session['ranges'], $video->duration_seconds * 1000);
        }
        foreach ($state['quizzes'] as $itemId => $quizState) {
            $item = $items->get((int) $itemId);
            $placement = $item?->type === 'quiz'
                ? QuizPlacement::query()->with('quiz.questions')->where('learning_item_id', (int) $itemId)->first()
                : null;
            if ($placement === null || ! is_array($quizState)
                || $quizState['attempts_used'] > $placement->base_attempt_limit
                || (isset($quizState['active']) && ! $this->validQuizAttemptState($placement, $quizState['active'], false))
                || (isset($quizState['passed']) && ! $this->validQuizAttemptState($placement, $quizState['passed'], true))) {
                $this->invalidState();
            }
        }
        foreach ($state['case_studies'] as $itemId => $caseState) {
            $item = $items->get((int) $itemId);
            $content = $item?->type === 'case_study' ? CourseCaseStudyContent::query()->with('scenes.options')->whereKey((int) $itemId)->first() : null;
            if ($content === null || $content->scenes->isEmpty() || ! is_array($caseState)) {
                $this->invalidState();
            }
            try {
                $selected = $this->validateCaseStudyDecisions($content, $caseState['decisions']);
            } catch (ValidationException) {
                $this->invalidState();
            }
            $score = (int) round($selected->sum(fn ($option): int => match ($option->quality) {
                'best' => 100, 'acceptable' => 60, 'poor' => 0, default => -1000,
            }) / $content->scenes->count());
            if ($score !== $caseState['score'] || ! in_array((int) $itemId, $state['completed_item_ids'], true)) {
                $this->invalidState();
            }
        }
        if ($state['needs_attention_item_id'] !== null) {
            $attention = $items->get($state['needs_attention_item_id']);
            if ($attention?->type !== 'quiz' || ! $attention->is_required || ! isset($state['quizzes'][(string) $attention->id])) {
                $this->invalidState();
            }
        }

        return $state;
    }

    private function caseStudyContent(int $itemId): CourseCaseStudyContent
    {
        $content = CourseCaseStudyContent::query()->with('scenes.options')->whereKey($itemId)->firstOrFail();
        abort_if($content->scenes->isEmpty(), 422, 'Graph Case Study tidak valid.');

        return $content;
    }

    /** @param array<int, array{scene_id: int, selected_option_id: int}> $decisions */
    private function validateCaseStudyDecisions(CourseCaseStudyContent $content, array $decisions): Collection
    {
        $scenes = $content->scenes->keyBy('id');
        $submitted = collect($decisions)->keyBy(fn (array $decision): int => (int) $decision['scene_id']);
        if ($submitted->count() !== count($decisions)
            || $submitted->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all() !== $scenes->keys()->map(fn ($id): int => (int) $id)->sort()->values()->all()) {
            throw ValidationException::withMessages(['decisions' => 'Keputusan harus tepat satu untuk setiap scene.']);
        }

        return $scenes->mapWithKeys(function ($scene) use ($submitted): array {
            $decision = $submitted->get($scene->id);
            $option = $scene->options->firstWhere('id', (int) $decision['selected_option_id']);
            if ($option === null) {
                throw ValidationException::withMessages(['decisions' => 'Opsi yang dipilih tidak sesuai dengan scene.']);
            }

            return [$scene->id => $option];
        });
    }

    /** @return array<string, mixed> */
    private function caseStudyProjection(array $state, LearningItem $item): array
    {
        $content = $this->caseStudyContent($item->id);
        $submitted = $state['case_studies'][(string) $item->id] ?? null;
        if (! is_array($submitted)) {
            return [
                'state' => 'ready',
                'item' => ['id' => $item->id, 'title' => $item->title, 'estimated_duration_seconds' => $item->estimated_duration_seconds, 'instructions' => $content->instructions],
                'scenes' => $content->scenes->map(fn ($scene): array => [
                    'id' => $scene->id, 'position' => $scene->position, 'situation' => $scene->situation,
                    'options' => $scene->options->map(fn ($option): array => [
                        'id' => $option->id, 'position' => $option->position, 'option_text' => $option->option_text,
                    ])->values()->all(),
                ])->values()->all(),
            ];
        }

        $selectedByScene = collect($submitted['decisions'])->keyBy('scene_id');

        return [
            'state' => 'completed',
            'submission_id' => null,
            'score' => $submitted['score'],
            'submitted_at' => date(DATE_ATOM, $submitted['submitted_at']),
            'item' => ['id' => $item->id, 'title' => $item->title, 'instructions' => $content->instructions],
            'scenes' => $content->scenes->map(function ($scene) use ($selectedByScene): array {
                $selectedId = $selectedByScene->get($scene->id)['selected_option_id'] ?? null;

                return [
                    'id' => $scene->id, 'position' => $scene->position, 'situation' => $scene->situation, 'selected_option_id' => $selectedId,
                    'options' => $scene->options->map(fn ($option): array => [
                        'id' => $option->id, 'position' => $option->position, 'option_text' => $option->option_text,
                        'quality' => $option->quality, 'feedback' => $option->feedback, 'best' => $option->quality === 'best', 'selected' => $selectedId === $option->id,
                    ])->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    private function validQuizAttemptState(QuizPlacement $placement, mixed $attempt, bool $passed): bool
    {
        if (! is_array($attempt)) {
            return false;
        }
        $questions = $placement->quiz->questions;
        $questionIds = $questions->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $orderedIds = collect($attempt['question_order'])->filter(fn (mixed $id): bool => is_int($id))->sort()->values()->all();
        if ($questionIds !== $orderedIds || count($attempt['question_order']) !== count($questionIds)
            || count($attempt['option_orders']) !== count($questionIds)) {
            return false;
        }
        foreach ($questions as $question) {
            $order = $attempt['option_orders'][(string) $question->id] ?? null;
            if (! is_array($order)
                || collect($order)->filter(fn (mixed $index): bool => is_int($index))->sort()->values()->all() !== range(0, count($question->options) - 1)) {
                return false;
            }
        }
        if ($passed) {
            foreach ($attempt['answers'] as $questionId => $answer) {
                $question = $questions->firstWhere('id', (int) $questionId);
                if ($question === null || ($answer !== null && (! is_int($answer) || $answer < 0 || $answer >= count($question->options)))) {
                    return false;
                }
            }
        }

        return true;
    }

    private function invalidState(): never
    {
        throw ValidationException::withMessages(['preview_state' => 'State Preview tidak lagi sesuai dengan Course Version. Mulai ulang Preview.']);
    }

    /** @return array<string, mixed> */
    private function quizAttemptProjection(QuizPlacement $placement, array $active): array
    {
        $questions = $placement->quiz->questions->keyBy('id');
        $projection = [];
        foreach ($active['question_order'] ?? [] as $position => $questionId) {
            $question = $questions->get($questionId);
            if ($question === null) {
                continue;
            }
            $options = collect($active['option_orders'][(string) $questionId] ?? [])->map(fn (int $index): mixed => $question->options[$index] ?? null)->filter(fn (mixed $option): bool => $option !== null)->values()->all();
            $projection[] = ['id' => $question->id, 'position' => $position + 1, 'question' => $question->question, 'options' => $options, 'answer' => null];
        }

        return [
            'attempt_id' => $active['attempt_id'],
            'attempt_number' => $active['attempt_number'],
            'started_at' => date(DATE_ATOM, $active['started_at']),
            'deadline_at' => is_int($active['deadline_at'] ?? null) ? date(DATE_ATOM, $active['deadline_at']) : null,
            'questions' => $projection,
        ];
    }

    /** @return array<int, array{0: int, 1: int}> */
    private function validRanges(mixed $ranges, int $durationMs): array
    {
        if (! is_array($ranges) || count($ranges) > (int) config('course_preview.max_video_ranges')) {
            throw ValidationException::withMessages(['preview_state' => 'Telemetry Preview tidak valid. Reset Preview untuk melanjutkan.']);
        }
        foreach ($ranges as $range) {
            if (! is_array($range) || count($range) !== 2 || ! is_int($range[0] ?? null) || ! is_int($range[1] ?? null)) {
                throw ValidationException::withMessages(['preview_state' => 'Telemetry Preview tidak valid. Reset Preview untuk melanjutkan.']);
            }
        }

        return WatchedRangeSet::normalize($ranges, $durationMs);
    }

    /** @return array{accepted: bool, credited: bool, covered_duration_ms: int, coverage_percent: float, completed: bool} */
    private function videoResult(array $ranges, int $durationMs, bool $accepted, bool $credited): array
    {
        $covered = WatchedRangeSet::coverage($ranges);

        return [
            'accepted' => $accepted,
            'credited' => $credited,
            'covered_duration_ms' => $covered,
            'coverage_percent' => $durationMs > 0 ? round(($covered / $durationMs) * 100, 2) : 0.0,
            'completed' => $covered * 100 >= $durationMs * (int) config('course_video.completion_percent'),
        ];
    }

    private function secondsToMilliseconds(float|int $seconds, int $durationMs): int
    {
        return max(0, min($durationMs, (int) round($seconds * 1000)));
    }
}
