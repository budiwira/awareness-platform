<?php

namespace App\Services;

use App\Models\CtfChallenge;
use App\Models\CtfChallengeVersion;
use App\Models\User;
use App\Support\Ctf\CtfCategory;
use App\Support\Ctf\CtfFlagNormalizer;
use App\Support\RichContentSanitizer;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CtfAuthoringService
{
    private const DIFFICULTIES = ['beginner', 'intermediate', 'advanced'];

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): CtfChallenge
    {
        $this->authorize($actor);

        return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $data): CtfChallenge {
            $now = now();
            $challengeId = $db->table('ctf_challenges')->insertGetId([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'category' => $data['category'],
                'difficulty' => $data['difficulty'],
                'hint' => null,
                'is_active' => true,
                'status' => 'draft',
                'lifecycle_state' => 'active',
                'awareness_score_weight' => $data['points'],
                'awareness_score_enabled' => true,
                'created_by' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $versionId = $db->table('ctf_challenge_versions')->insertGetId([
                'challenge_id' => $challengeId,
                'version_number' => 1,
                'state' => 'draft',
                ...$this->content($data),
                'hint' => null,
                'review_required' => true,
                'provenance' => 'authored',
                'created_by' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (isset($data['flag']) && is_string($data['flag']) && $data['flag'] !== '') {
                $this->writeVerifier($db, $versionId, $data['flag']);
            }
            $this->persistLearningContent($db, $actor, $challengeId, $versionId, $data);
            $this->assertPersistedContentDoesNotContainRawFlag($db, $versionId, $this->rawFlag($data));
            $this->audit($db, $actor, 'ctf.challenge.created', $challengeId, ['version_id' => $versionId, 'version_number' => 1]);
            $this->audit($db, $actor, 'ctf.version.created', $challengeId, ['version_id' => $versionId, 'version_number' => 1]);

            return $this->challengeModel($db, $challengeId);
        });
    }

    /** @param array<string, mixed> $data */
    public function updateDraft(User $actor, int $challengeId, int $versionId, array $data): CtfChallengeVersion
    {
        $this->authorize($actor);

        return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId, $versionId, $data): CtfChallengeVersion {
            $this->lockedActiveChallenge($db, $challengeId);
            $version = $db->table('ctf_challenge_versions')
                ->where('id', $versionId)->where('challenge_id', $challengeId)->lockForUpdate()->first();
            if (! $version || $version->state !== 'draft') {
                throw ValidationException::withMessages(['version' => 'Hanya versi Draft yang dapat diubah.']);
            }

            $rawFlag = $this->rawFlag($data);
            $hasVerifier = $db->table('ctf_challenge_version_verifiers')
                ->where('challenge_version_id', $versionId)
                ->first(['challenge_version_id']) !== null;
            if ($hasVerifier && $rawFlag === null) {
                throw ValidationException::withMessages([
                    'flag' => 'Masukkan flag untuk memvalidasi bahwa konten draft tidak memuat jawaban rahasia.',
                ]);
            }

            $content = $this->content($data);
            $db->table('ctf_challenge_versions')->where('id', $versionId)->update([...$content, 'updated_at' => now()]);
            if ($rawFlag !== null) {
                $this->writeVerifier($db, $versionId, $rawFlag);
            }
            $this->persistLearningContent($db, $actor, $challengeId, $versionId, $data);
            $this->assertPersistedContentDoesNotContainRawFlag($db, $versionId, $rawFlag);
            $this->audit($db, $actor, 'ctf.draft.updated', $challengeId, [
                'version_id' => $versionId,
                'version_number' => (int) $version->version_number,
                'points_changed' => (int) $version->points !== (int) $content['points'],
                'flag_configuration_changed' => isset($data['flag']) && $data['flag'] !== '',
            ]);

            return $this->versionModel($db, $versionId);
        });
    }

    public function createDraft(User $actor, int $challengeId): CtfChallengeVersion
    {
        $this->authorize($actor);

        try {
            return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId): CtfChallengeVersion {
                $challenge = $this->lockedActiveChallenge($db, $challengeId);
                $existing = $db->table('ctf_challenge_versions')
                    ->where('challenge_id', $challengeId)->where('state', 'draft')->lockForUpdate()->first();
                if ($existing) {
                    return $this->versionModel($db, (int) $existing->id);
                }
                if ($challenge->current_published_version_id === null) {
                    throw ValidationException::withMessages(['version' => 'Challenge ini belum memiliki versi terbit untuk disalin.']);
                }
                $published = $db->table('ctf_challenge_versions')
                    ->where('id', $challenge->current_published_version_id)
                    ->where('challenge_id', $challengeId)->where('state', 'published')->lockForUpdate()->first();
                if (! $published) {
                    throw ValidationException::withMessages(['version' => 'Versi terbit saat ini tidak valid.']);
                }

                $number = (int) $db->table('ctf_challenge_versions')->where('challenge_id', $challengeId)->max('version_number') + 1;
                $now = now();
                $versionId = $db->table('ctf_challenge_versions')->insertGetId([
                    'challenge_id' => $challengeId,
                    'version_number' => $number,
                    'state' => 'draft',
                    'title' => $published->title,
                    'description' => $published->description,
                    'category' => $published->category,
                    'difficulty' => $published->difficulty,
                    'points' => $published->points,
                    'hint' => null,
                    'review_required' => true,
                    'provenance' => 'authored',
                    'created_by' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $verifier = $db->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $published->id)->first([
                    'challenge_version_id', 'verifier_algorithm', 'normalization_version', 'verification_key_version', 'requires_rekey',
                ]);
                if ($verifier && $verifier->verifier_algorithm === 'hmac-sha256' && ! $verifier->requires_rekey) {
                    $db->select('SELECT public.clone_canonical_ctf_verifier(?, ?)', [$published->id, $versionId]);
                }
                $this->cloneLearningContent($db, (int) $published->id, $versionId);
                $this->audit($db, $actor, 'ctf.version.created', $challengeId, [
                    'version_id' => $versionId,
                    'version_number' => $number,
                    'source_version_id' => (int) $published->id,
                ]);

                return $this->versionModel($db, $versionId);
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23505') {
                $existing = $this->connection()->table('ctf_challenge_versions')
                    ->where('challenge_id', $challengeId)->where('state', 'draft')->first();
                if ($existing) {
                    return $this->versionModel($this->connection(), (int) $existing->id);
                }
            }
            throw $exception;
        }
    }

    public function publish(
        User $actor,
        int $challengeId,
        int $versionId,
        string $rawFlag,
        ?Closure $afterRetire = null,
    ): CtfChallengeVersion {
        $this->authorize($actor);

        return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId, $versionId, $rawFlag, $afterRetire): CtfChallengeVersion {
            $challenge = $this->lockedActiveChallenge($db, $challengeId);
            $draft = $db->table('ctf_challenge_versions')
                ->where('id', $versionId)->where('challenge_id', $challengeId)->lockForUpdate()->first();
            if (! $draft || $draft->state !== 'draft') {
                throw ValidationException::withMessages(['version' => 'Draft berubah atau sudah diterbitkan. Muat ulang halaman.']);
            }
            $this->assertPublishable($db, $draft);
            $this->writeVerifier($db, $versionId, $rawFlag);
            $this->assertPersistedContentDoesNotContainRawFlag($db, $versionId, $rawFlag);

            $oldId = $challenge->current_published_version_id ? (int) $challenge->current_published_version_id : null;
            if ($oldId !== null) {
                $old = $db->table('ctf_challenge_versions')->where('id', $oldId)->where('state', 'published')->lockForUpdate()->first();
                if (! $old || (int) $old->challenge_id !== $challengeId) {
                    throw ValidationException::withMessages(['version' => 'Versi terbit saat ini berubah. Muat ulang halaman.']);
                }
                $db->table('ctf_challenge_versions')->where('id', $oldId)->update(['state' => 'retired', 'retired_at' => now(), 'updated_at' => now()]);
                $this->audit($db, $actor, 'ctf.version.retired', $challengeId, ['version_id' => $oldId, 'replacement_version_id' => $versionId]);
            }

            if ($afterRetire) {
                $afterRetire();
            }

            $now = now();
            $db->table('ctf_challenge_versions')->where('id', $versionId)->update(['state' => 'published', 'published_at' => $now, 'updated_at' => $now]);
            $db->table('ctf_challenges')->where('id', $challengeId)->update([
                'current_published_version_id' => $versionId,
                'title' => $draft->title,
                'description' => $draft->description,
                'category' => $draft->category,
                'difficulty' => $draft->difficulty,
                'status' => 'published',
                'is_active' => true,
                'updated_at' => $now,
            ]);
            $this->audit($db, $actor, 'ctf.version.published', $challengeId, [
                'version_id' => $versionId,
                'version_number' => (int) $draft->version_number,
                'replaced_version_id' => $oldId,
            ]);

            return $this->versionModel($db, $versionId);
        });
    }

    public function archive(User $actor, int $challengeId): void
    {
        $this->authorize($actor);
        $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId): void {
            $challenge = $this->lockedActiveChallenge($db, $challengeId);
            $publishedId = $challenge->current_published_version_id ? (int) $challenge->current_published_version_id : null;
            if ($publishedId !== null) {
                $published = $db->table('ctf_challenge_versions')->where('id', $publishedId)->where('state', 'published')->lockForUpdate()->first();
                if (! $published) {
                    throw ValidationException::withMessages(['version' => 'Versi terbit saat ini tidak valid.']);
                }
                $db->table('ctf_challenge_versions')->where('id', $publishedId)->update(['state' => 'retired', 'retired_at' => now(), 'updated_at' => now()]);
                $this->audit($db, $actor, 'ctf.version.retired', $challengeId, ['version_id' => $publishedId, 'reason' => 'challenge_archived']);
            }
            $db->table('ctf_challenges')->where('id', $challengeId)->update([
                'lifecycle_state' => 'archived',
                'status' => 'archived',
                'is_active' => false,
                'current_published_version_id' => null,
                'archived_by' => $actor->id,
                'archived_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($db, $actor, 'ctf.challenge.archived', $challengeId, ['retired_version_id' => $publishedId]);
        });
    }

    public function assertPublishable(ConnectionInterface $db, object $version): void
    {
        $issues = [];
        if (trim((string) $version->title) === '') {
            $issues['title'] = 'Judul wajib diisi sebelum terbit.';
        }
        if (! CtfCategory::isCompatiblePersistedValue((string) $version->category)) {
            $issues['category'] = 'Kategori tidak valid.';
        }
        if (! in_array($version->difficulty, self::DIFFICULTIES, true)) {
            $issues['difficulty'] = 'Kesulitan tidak valid.';
        }
        if ((int) $version->points < 10 || (int) $version->points > 1000) {
            $issues['points'] = 'Poin harus antara 10 dan 1000.';
        }
        $verifier = $db->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $version->id)->first([
            'challenge_version_id', 'verifier_algorithm', 'normalization_version', 'verification_key_version', 'requires_rekey',
        ]);
        if (! $verifier
            || $verifier->verifier_algorithm !== 'hmac-sha256'
            || $verifier->normalization_version !== CtfFlagNormalizer::CANONICAL_VERSION
            || (int) $verifier->verification_key_version !== (int) config('ctf.verification.current_key_version')
            || $verifier->requires_rekey) {
            $issues['flag'] = 'Flag canonical HMAC wajib dikonfigurasi sebelum terbit.';
        }
        $hints = $db->table('ctf_challenge_version_hints')
            ->where('challenge_version_id', $version->id)
            ->orderBy('position')
            ->get(['position', 'body_html', 'unlock_after_incorrect_attempts']);
        $expectedPosition = 1;
        $previousThreshold = 0;
        foreach ($hints as $hint) {
            $threshold = (int) $hint->unlock_after_incorrect_attempts;
            if ((int) $hint->position !== $expectedPosition
                || $threshold < $previousThreshold
                || ! $this->hasMeaningfulContent((string) $hint->body_html)) {
                $issues['hints'] = 'Urutan, ambang, atau isi hint belum valid.';
                break;
            }
            $expectedPosition++;
            $previousThreshold = $threshold;
        }
        if ($hints->count() > 3) {
            $issues['hints'] = 'Maksimal tiga hint dapat diterbitkan.';
        }
        if ((bool) $version->review_required) {
            $review = $db->table('ctf_challenge_version_reviews')
                ->where('challenge_version_id', $version->id)
                ->first(['solution_explanation_html', 'security_concept_html', 'remediation_html']);
            if (! $review) {
                $issues['review'] = 'Review pasca-solve wajib dilengkapi sebelum terbit.';
            } else {
                foreach ([
                    'solution_explanation_html' => 'Penjelasan solusi wajib dilengkapi sebelum terbit.',
                    'security_concept_html' => 'Konsep keamanan wajib dilengkapi sebelum terbit.',
                    'remediation_html' => 'Remediasi wajib dilengkapi sebelum terbit.',
                ] as $field => $message) {
                    if (! $this->hasMeaningfulContent((string) ($review->{$field} ?? ''))) {
                        $issues["review.{$field}"] = $message;
                    }
                }
            }
        }
        if ($issues !== []) {
            throw ValidationException::withMessages($issues);
        }
    }

    private function writeVerifier(ConnectionInterface $db, int $versionId, string $rawFlag): void
    {
        $keyVersion = (int) config('ctf.verification.current_key_version');
        $key = config("ctf.verification.keys.{$keyVersion}");
        if (! is_string($key) || strlen($key) < 32) {
            throw ValidationException::withMessages(['flag' => 'Kunci verifikasi CTF belum dikonfigurasi dengan aman.']);
        }
        $verifier = hash_hmac('sha256', CtfFlagNormalizer::canonical($rawFlag), $key, true);
        $exists = $db->table('ctf_challenge_version_verifiers')
            ->where('challenge_version_id', $versionId)
            ->first(['challenge_version_id']) !== null;
        if ($exists) {
            $db->statement(<<<'SQL'
                UPDATE ctf_challenge_version_verifiers
                SET verifier_algorithm = 'hmac-sha256',
                    normalization_version = 'ascii-trim-casefold-v1',
                    verification_key_version = ?,
                    verifier = decode(?, 'hex'),
                    requires_rekey = false,
                    updated_at = ?
                WHERE challenge_version_id = ?
            SQL, [$keyVersion, bin2hex($verifier), now(), $versionId]);
        } else {
            $db->statement(<<<'SQL'
                INSERT INTO ctf_challenge_version_verifiers
                    (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
                VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', ?, decode(?, 'hex'), false, ?, ?)
            SQL, [$versionId, $keyVersion, bin2hex($verifier), now(), now()]);
        }
    }

    private function lockedActiveChallenge(ConnectionInterface $db, int $challengeId): object
    {
        $challenge = $db->table('ctf_challenges')->where('id', $challengeId)->lockForUpdate()->first();
        if (! $challenge || $challenge->lifecycle_state !== 'active') {
            throw ValidationException::withMessages(['challenge' => 'Challenge arsip atau tidak tersedia tidak dapat diubah.']);
        }

        return $challenge;
    }

    /** @param array<string, mixed> $data */
    private function content(array $data): array
    {
        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'category' => $data['category'],
            'difficulty' => $data['difficulty'],
            'points' => $data['points'],
        ];
    }

    /** @param array<string, mixed> $data */
    private function rawFlag(array $data): ?string
    {
        return isset($data['flag']) && is_string($data['flag']) && trim($data['flag']) !== ''
            ? $data['flag']
            : null;
    }

    /** @param array<string, mixed> $data */
    private function persistLearningContent(
        ConnectionInterface $db,
        User $actor,
        int $challengeId,
        int $versionId,
        array $data,
    ): void {
        if (! array_key_exists('hints', $data) && ! array_key_exists('review', $data)) {
            return;
        }

        $rawFlag = $this->rawFlag($data);
        if (array_key_exists('hints', $data)) {
            $hints = $this->normalizeHints($data['hints'], $rawFlag);
            $db->table('ctf_challenge_version_hints')->where('challenge_version_id', $versionId)->delete();
            foreach ($hints as $hint) {
                $db->table('ctf_challenge_version_hints')->insert([
                    'challenge_version_id' => $versionId,
                    ...$hint,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        if (array_key_exists('review', $data)) {
            $review = $this->normalizeReview($data['review'], $rawFlag);
            if ($review === null) {
                $db->table('ctf_challenge_version_reviews')->where('challenge_version_id', $versionId)->delete();
            } else {
                $existingReview = $db->table('ctf_challenge_version_reviews')
                    ->where('challenge_version_id', $versionId)
                    ->exists();
                if ($existingReview) {
                    $db->table('ctf_challenge_version_reviews')
                        ->where('challenge_version_id', $versionId)
                        ->update([...$review, 'updated_at' => now()]);
                } else {
                    $db->table('ctf_challenge_version_reviews')->insert([
                        'challenge_version_id' => $versionId,
                        ...$review,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }
        }

        $version = $db->table('ctf_challenge_versions')->where('id', $versionId)->first(['review_required']);
        $reviewConfigured = $db->table('ctf_challenge_version_reviews')
            ->where('challenge_version_id', $versionId)
            ->exists();
        $this->audit($db, $actor, 'ctf.version.learning_content.updated', $challengeId, [
            'challenge_id' => $challengeId,
            'challenge_version_id' => $versionId,
            'hint_count' => $db->table('ctf_challenge_version_hints')->where('challenge_version_id', $versionId)->count(),
            'review_configured' => $reviewConfigured,
            'review_required' => (bool) $version->review_required,
        ]);
    }

    private function cloneLearningContent(ConnectionInterface $db, int $sourceVersionId, int $targetVersionId): void
    {
        $now = now();
        $hints = $db->table('ctf_challenge_version_hints')
            ->where('challenge_version_id', $sourceVersionId)
            ->orderBy('position')
            ->get(['position', 'title', 'body_html', 'unlock_after_incorrect_attempts']);
        foreach ($hints as $hint) {
            $db->table('ctf_challenge_version_hints')->insert([
                'challenge_version_id' => $targetVersionId,
                'position' => $hint->position,
                'title' => $hint->title,
                'body_html' => RichContentSanitizer::cleanCtfRichContent((string) $hint->body_html),
                'unlock_after_incorrect_attempts' => $hint->unlock_after_incorrect_attempts,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $review = $db->table('ctf_challenge_version_reviews')
            ->where('challenge_version_id', $sourceVersionId)
            ->first(['solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html']);
        if ($review) {
            $db->table('ctf_challenge_version_reviews')->insert([
                'challenge_version_id' => $targetVersionId,
                'solution_explanation_html' => $this->sanitizeOptional($review->solution_explanation_html),
                'security_concept_html' => $this->sanitizeOptional($review->security_concept_html),
                'common_mistakes_html' => $this->sanitizeOptional($review->common_mistakes_html),
                'remediation_html' => $this->sanitizeOptional($review->remediation_html),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    /** @return list<array{position: int, title: ?string, body_html: string, unlock_after_incorrect_attempts: int}> */
    private function normalizeHints(mixed $value, ?string $rawFlag): array
    {
        if (! is_array($value) || count($value) > 3) {
            throw ValidationException::withMessages(['hints' => 'Hint harus berupa daftar dengan maksimal tiga item.']);
        }

        $normalized = [];
        foreach (array_values($value) as $index => $hint) {
            if (! is_array($hint)) {
                throw ValidationException::withMessages(['hints' => 'Struktur hint tidak valid.']);
            }
            $position = filter_var($hint['position'] ?? null, FILTER_VALIDATE_INT);
            $threshold = filter_var($hint['unlock_after_incorrect_attempts'] ?? null, FILTER_VALIDATE_INT);
            $title = isset($hint['title']) ? trim((string) $hint['title']) : '';
            $body = RichContentSanitizer::cleanCtfRichContent((string) ($hint['body_html'] ?? ''));
            if ($position === false || $position < 1 || $position > 3) {
                throw ValidationException::withMessages(["hints.{$index}.position" => 'Posisi hint harus antara 1 dan 3.']);
            }
            if ($threshold === false || $threshold < 0) {
                throw ValidationException::withMessages(["hints.{$index}.unlock_after_incorrect_attempts" => 'Ambang attempt harus bilangan bulat minimal 0.']);
            }
            if (mb_strlen($title) > 255) {
                throw ValidationException::withMessages(["hints.{$index}.title" => 'Judul hint maksimal 255 karakter.']);
            }
            if (! $this->hasMeaningfulContent($body)) {
                throw ValidationException::withMessages(["hints.{$index}.body_html" => 'Isi hint wajib berisi teks yang bermakna.']);
            }
            $this->assertDoesNotContainRawFlag($rawFlag, [$title, $body], "hints.{$index}.body_html");
            $normalized[] = [
                'position' => (int) $position,
                'title' => $title !== '' ? $title : null,
                'body_html' => $body,
                'unlock_after_incorrect_attempts' => (int) $threshold,
            ];
        }

        usort($normalized, fn (array $left, array $right): int => $left['position'] <=> $right['position']);
        $previousThreshold = 0;
        foreach ($normalized as $index => $hint) {
            if ($hint['position'] !== $index + 1) {
                throw ValidationException::withMessages(['hints' => 'Posisi hint harus unik dan berurutan mulai dari 1.']);
            }
            if ($hint['unlock_after_incorrect_attempts'] < $previousThreshold) {
                throw ValidationException::withMessages(['hints' => 'Ambang attempt hint harus tidak menurun sesuai urutan.']);
            }
            $previousThreshold = $hint['unlock_after_incorrect_attempts'];
        }

        return $normalized;
    }

    /** @return array{solution_explanation_html: ?string, security_concept_html: ?string, common_mistakes_html: ?string, remediation_html: ?string}|null */
    private function normalizeReview(mixed $value, ?string $rawFlag): ?array
    {
        if ($value === null || $value === []) {
            return null;
        }
        if (! is_array($value)) {
            throw ValidationException::withMessages(['review' => 'Struktur review tidak valid.']);
        }

        $review = [];
        foreach (['solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html'] as $field) {
            $review[$field] = $this->sanitizeOptional($value[$field] ?? null);
        }
        if (collect($review)->every(fn (?string $content): bool => $content === null)) {
            return null;
        }
        $this->assertDoesNotContainRawFlag($rawFlag, array_values($review), 'review');

        return $review;
    }

    private function sanitizeOptional(mixed $value): ?string
    {
        $sanitized = RichContentSanitizer::cleanCtfRichContent((string) ($value ?? ''));

        return $this->hasMeaningfulContent($sanitized) ? $sanitized : null;
    }

    /** @param array<int, ?string> $content */
    private function assertDoesNotContainRawFlag(?string $rawFlag, array $content, string $field): void
    {
        if ($rawFlag === null) {
            return;
        }
        $canonicalFlag = CtfFlagNormalizer::canonical($rawFlag);
        foreach ($content as $value) {
            $plain = html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $normalizedContent = mb_strtolower(trim($plain), 'UTF-8');
            if ($normalizedContent !== '' && str_contains($normalizedContent, $canonicalFlag)) {
                throw ValidationException::withMessages([$field => 'Konten pembelajaran tidak boleh memuat flag rahasia.']);
            }
        }
    }

    private function assertPersistedContentDoesNotContainRawFlag(
        ConnectionInterface $db,
        int $versionId,
        ?string $rawFlag,
    ): void {
        if ($rawFlag === null) {
            return;
        }

        $version = $db->table('ctf_challenge_versions')->where('id', $versionId)
            ->first(['title', 'description']);
        if (! $version) {
            throw new RuntimeException('ChallengeVersion authoring result disappeared.');
        }

        $content = [$version->title, $version->description];
        foreach ($db->table('ctf_challenge_version_hints')->where('challenge_version_id', $versionId)
            ->get(['title', 'body_html']) as $hint) {
            $content[] = $hint->title;
            $content[] = $hint->body_html;
        }

        $review = $db->table('ctf_challenge_version_reviews')->where('challenge_version_id', $versionId)
            ->first(['solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html']);
        if ($review) {
            $content = [...$content, ...array_values((array) $review)];
        }

        $this->assertDoesNotContainRawFlag($rawFlag, $content, 'content');
    }

    private function hasMeaningfulContent(string $html): bool
    {
        return trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) !== '';
    }

    /** @param array<string, mixed> $properties */
    private function audit(ConnectionInterface $db, User $actor, string $action, int $challengeId, array $properties): void
    {
        $db->table('audit_logs')->insert([
            'tenant_id' => null,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => CtfChallenge::class,
            'subject_id' => (string) $challengeId,
            'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    private function challengeModel(ConnectionInterface $db, int $id): CtfChallenge
    {
        $row = (array) $db->table('ctf_challenges')->where('id', $id)->first();
        if ($row === []) {
            throw new RuntimeException('Challenge authoring result disappeared.');
        }

        return (new CtfChallenge)->setConnection('pgsql_ctf_authoring')->newFromBuilder($row);
    }

    private function versionModel(ConnectionInterface $db, int $id): CtfChallengeVersion
    {
        $row = (array) $db->table('ctf_challenge_versions')->where('id', $id)->first();
        if ($row === []) {
            throw new RuntimeException('ChallengeVersion authoring result disappeared.');
        }

        return (new CtfChallengeVersion)->setConnection('pgsql_ctf_authoring')->newFromBuilder($row);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection('pgsql_ctf_authoring');
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isSuperAdmin(), 403);
    }
}
