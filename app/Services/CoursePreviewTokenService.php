<?php

namespace App\Services;

use App\Models\Course;
use App\Models\CourseVersion;
use App\Models\User;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use JsonException;

class CoursePreviewTokenService
{
    /** @return array<string, mixed> */
    public function fresh(User $actor, Course $course, CourseVersion $version): array
    {
        $now = now();

        return [
            'format' => (int) config('course_preview.format'),
            'user_id' => (int) $actor->id,
            'course_id' => (int) $course->id,
            'course_version_id' => (int) $version->id,
            'issued_at' => $now->timestamp,
            'expires_at' => $now->copy()->addMinutes((int) config('course_preview.ttl_minutes'))->timestamp,
            'completed_item_ids' => [],
            'videos' => [],
            'quizzes' => [],
            'case_studies' => [],
            'needs_attention_item_id' => null,
        ];
    }

    /** @param array<string, mixed> $state */
    public function encrypt(array $state): string
    {
        try {
            $token = Crypt::encryptString(json_encode($state, JSON_THROW_ON_ERROR));
        } catch (JsonException) {
            throw ValidationException::withMessages(['preview_state' => 'State Preview tidak valid. Mulai ulang Preview.']);
        }
        if (strlen($token) > (int) config('course_preview.max_token_bytes')) {
            throw ValidationException::withMessages(['preview_state' => 'State Preview terlalu besar. Reset Preview untuk melanjutkan.']);
        }

        return $token;
    }

    /** @return array<string, mixed> */
    public function decrypt(string $token, User $actor, Course $course, CourseVersion $version): array
    {
        if ($token === '' || strlen($token) > (int) config('course_preview.max_token_bytes')) {
            throw ValidationException::withMessages(['preview_state' => 'State Preview tidak valid. Mulai ulang Preview.']);
        }

        try {
            $state = json_decode(Crypt::decryptString($token), true, 32, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw ValidationException::withMessages(['preview_state' => 'State Preview tidak valid atau telah berubah. Mulai ulang Preview.']);
        }

        if (! is_array($state)
            || array_diff(array_keys($state), ['format', 'user_id', 'course_id', 'course_version_id', 'issued_at', 'expires_at', 'completed_item_ids', 'videos', 'quizzes', 'case_studies', 'needs_attention_item_id']) !== []
            || count($state) !== 11
            || ($state['format'] ?? null) !== (int) config('course_preview.format')
            || ($state['user_id'] ?? null) !== (int) $actor->id
            || ($state['course_id'] ?? null) !== (int) $course->id
            || ($state['course_version_id'] ?? null) !== (int) $version->id
            || ! is_int($state['issued_at'] ?? null)
            || ! is_int($state['expires_at'] ?? null)
            || $state['issued_at'] > now()->timestamp + 60
            || $state['expires_at'] <= now()->timestamp
            || $state['expires_at'] - $state['issued_at'] > ((int) config('course_preview.ttl_minutes') * 60)
            || ! is_array($state['completed_item_ids'] ?? null)
            || count($state['completed_item_ids']) > (int) config('course_preview.max_completed_items')
            || ! is_array($state['videos'] ?? null)
            || count($state['videos']) > (int) config('course_preview.max_completed_items')
            || ! is_array($state['quizzes'] ?? null)
            || count($state['quizzes']) > (int) config('course_preview.max_completed_items')
            || ! is_array($state['case_studies'] ?? null)
            || count($state['case_studies']) > (int) config('course_preview.max_completed_items')
            || (! is_null($state['needs_attention_item_id'] ?? null) && ! is_int($state['needs_attention_item_id']))) {
            throw ValidationException::withMessages(['preview_state' => 'State Preview telah kedaluwarsa atau tidak sesuai konteks. Mulai ulang Preview.']);
        }

        if (array_values($state['completed_item_ids']) !== $state['completed_item_ids']
            || collect($state['completed_item_ids'])->contains(fn (mixed $id): bool => ! is_int($id) || $id < 1)
            || count(array_unique($state['completed_item_ids'])) !== count($state['completed_item_ids'])
            || ! $this->validVideoStates($state['videos'])
            || ! $this->validQuizStates($state['quizzes'])
            || ! $this->validCaseStudyStates($state['case_studies'])
            || $this->containsForbiddenAnswerKey($state)) {
            throw ValidationException::withMessages(['preview_state' => 'State Preview berisi item yang tidak valid. Mulai ulang Preview.']);
        }

        return $state;
    }

    /** @param array<mixed> $videos */
    private function validVideoStates(array $videos): bool
    {
        foreach ($videos as $itemId => $session) {
            if (! ctype_digit((string) $itemId) || (int) $itemId < 1 || ! is_array($session)
                || array_diff(array_keys($session), ['session_id', 'sequence', 'last_position_ms', 'last_client_elapsed_ms', 'last_server_at', 'expires_at', 'ranges']) !== []
                || count($session) !== 7
                || ! is_string($session['session_id'] ?? null) || ! Str::isUuid($session['session_id'])
                || ! is_int($session['sequence'] ?? null) || $session['sequence'] < 0
                || ! $this->nullableNonNegativeInt($session['last_position_ms'] ?? null)
                || ! $this->nullableNonNegativeInt($session['last_client_elapsed_ms'] ?? null)
                || ! $this->nullableNonNegativeInt($session['last_server_at'] ?? null)
                || ! is_int($session['expires_at'] ?? null)
                || ! is_array($session['ranges'] ?? null)
                || count($session['ranges']) > (int) config('course_preview.max_video_ranges')) {
                return false;
            }
        }

        return true;
    }

    /** @param array<mixed> $quizzes */
    private function validQuizStates(array $quizzes): bool
    {
        foreach ($quizzes as $itemId => $quiz) {
            if (! ctype_digit((string) $itemId) || (int) $itemId < 1 || ! is_array($quiz)
                || array_diff(array_keys($quiz), ['attempts_used', 'active', 'passed']) !== []
                || ! is_int($quiz['attempts_used'] ?? null) || $quiz['attempts_used'] < 0
                || (isset($quiz['active']) && ! $this->validAttempt($quiz['active'], false))
                || (isset($quiz['passed']) && ! $this->validAttempt($quiz['passed'], true))) {
                return false;
            }
        }

        return true;
    }

    /** @param array<mixed> $caseStudies */
    private function validCaseStudyStates(array $caseStudies): bool
    {
        foreach ($caseStudies as $itemId => $caseStudy) {
            if (! ctype_digit((string) $itemId) || (int) $itemId < 1 || ! is_array($caseStudy)
                || array_diff(array_keys($caseStudy), ['score', 'submitted_at', 'decisions']) !== []
                || count($caseStudy) !== 3
                || ! is_int($caseStudy['score'] ?? null) || $caseStudy['score'] < 0 || $caseStudy['score'] > 100
                || ! is_int($caseStudy['submitted_at'] ?? null)
                || ! is_array($caseStudy['decisions'] ?? null)
                || array_values($caseStudy['decisions']) !== $caseStudy['decisions']) {
                return false;
            }
            foreach ($caseStudy['decisions'] as $decision) {
                if (! is_array($decision)
                    || array_diff(array_keys($decision), ['scene_id', 'selected_option_id']) !== []
                    || count($decision) !== 2
                    || ! is_int($decision['scene_id'] ?? null) || $decision['scene_id'] < 1
                    || ! is_int($decision['selected_option_id'] ?? null) || $decision['selected_option_id'] < 1) {
                    return false;
                }
            }
        }

        return true;
    }

    private function validAttempt(mixed $attempt, bool $passed): bool
    {
        if (! is_array($attempt)) {
            return false;
        }
        $allowed = $passed
            ? ['attempt_id', 'score', 'answers', 'question_order', 'option_orders']
            : ['attempt_id', 'attempt_number', 'started_at', 'deadline_at', 'question_order', 'option_orders'];
        if (array_diff(array_keys($attempt), $allowed) !== [] || count($attempt) !== count($allowed)
            || ! is_string($attempt['attempt_id'] ?? null) || ! Str::isUuid($attempt['attempt_id'])
            || ! is_array($attempt['question_order'] ?? null) || ! is_array($attempt['option_orders'] ?? null)) {
            return false;
        }
        if ($passed) {
            return (is_int($attempt['score'] ?? null) || is_float($attempt['score'] ?? null))
                && $attempt['score'] >= 0 && $attempt['score'] <= 100
                && is_array($attempt['answers'] ?? null);
        }

        return is_int($attempt['attempt_number'] ?? null) && $attempt['attempt_number'] > 0
            && is_int($attempt['started_at'] ?? null)
            && (! isset($attempt['deadline_at']) || is_int($attempt['deadline_at']));
    }

    private function nullableNonNegativeInt(mixed $value): bool
    {
        return $value === null || (is_int($value) && $value >= 0);
    }

    private function containsForbiddenAnswerKey(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }
        foreach ($value as $key => $nested) {
            if (in_array($key, ['correct_index', 'original_correct_index', 'explanation'], true)
                || $this->containsForbiddenAnswerKey($nested)) {
                return true;
            }
        }

        return false;
    }
}
