<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\CtfGradingUnavailableException;
use App\Models\CtfChallenge;
use App\Models\CtfSolve;
use App\Models\User;
use App\Support\Ctf\CtfGradingOutcome;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;

class CtfGradingService
{
    public function __construct(
        private readonly UserAccessManager $access,
        private readonly CtfVerifierService $verifier,
    ) {}

    public function grade(User $user, CtfChallenge $challenge, string $candidate): CtfGradingOutcome
    {
        if (! $user->is_active
            || $user->role !== UserRole::User
            || $user->tenant_id === null
            || $user->tenant === null
            || ! $this->access->hasFeatureAccess($user, 'ctf')) {
            return new CtfGradingOutcome(CtfGradingOutcome::ACCESS_DENIED);
        }

        $version = DB::table('ctf_challenges as challenge')
            ->join('ctf_challenge_versions as version', 'version.id', '=', 'challenge.current_published_version_id')
            ->where('challenge.id', $challenge->id)
            ->where('challenge.lifecycle_state', 'active')
            ->where('challenge.is_active', true)
            ->where('challenge.status', 'published')
            ->where('version.state', 'published')
            ->select(['version.id'])
            ->first();

        if (! $version) {
            return new CtfGradingOutcome(CtfGradingOutcome::UNAVAILABLE);
        }

        $already = CtfSolve::query()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->where('challenge_id', $challenge->id)
            ->first(['id']);
        if ($already) {
            return new CtfGradingOutcome(CtfGradingOutcome::ALREADY_SOLVED, resultId: (int) $already->id);
        }

        $limited = $this->consumeRateLimit((string) $user->tenant_id, (int) $user->id, (int) $version->id);
        if ($limited !== null) {
            return $limited;
        }

        return $this->gradeInTransaction($user, $challenge, (int) $version->id, $candidate);
    }

    private function consumeRateLimit(string $tenantId, int $userId, int $versionId): ?CtfGradingOutcome
    {
        $resolver = RateLimiter::limiter('ctf-submissions');
        $limit = $resolver ? $resolver($tenantId, $userId, $versionId) : null;

        if (! $limit instanceof Limit || ! is_string($limit->key) || $limit->key === '') {
            throw new LogicException('The named CTF submission limiter is not configured correctly.');
        }

        if (RateLimiter::tooManyAttempts($limit->key, $limit->maxAttempts)) {
            return new CtfGradingOutcome(
                CtfGradingOutcome::RATE_LIMITED,
                retryAfter: RateLimiter::availableIn($limit->key),
            );
        }

        RateLimiter::hit($limit->key, $limit->decaySeconds);

        return null;
    }

    private function gradeInTransaction(User $user, CtfChallenge $challenge, int $expectedVersionId, string $candidate): CtfGradingOutcome
    {
        $grader = DB::connection('pgsql_ctf_grader');

        return $grader->transaction(function () use ($grader, $user, $challenge, $expectedVersionId, $candidate): CtfGradingOutcome {
            $grader->select(
                "SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', 'user', true)",
                [(string) $user->tenant_id, (string) $user->id],
            );
            $grader->select(
                'SELECT pg_advisory_xact_lock(public.ctf_actor_challenge_lock_key(?::uuid, ?::bigint, ?::bigint))',
                [(string) $user->tenant_id, (string) $user->id, (string) $challenge->id],
            );

            $currentVersionId = $grader->scalar(
                'SELECT public.ctf_lock_current_grading_version(?::bigint)',
                [(string) $challenge->id],
            );
            if ($currentVersionId === null || (int) $currentVersionId !== $expectedVersionId) {
                return new CtfGradingOutcome(CtfGradingOutcome::UNAVAILABLE);
            }

            $definition = $grader->selectOne(<<<'SQL'
                SELECT challenge.id AS challenge_id,
                       version.id AS version_id,
                       version.points,
                       verifier.verifier_algorithm,
                       verifier.normalization_version,
                       verifier.verification_key_version,
                       verifier.requires_rekey,
                       encode(verifier.verifier, 'hex') AS verifier_hex
                FROM ctf_challenges challenge
                JOIN ctf_challenge_versions version
                  ON version.id = challenge.current_published_version_id
                JOIN ctf_challenge_version_verifiers verifier
                  ON verifier.challenge_version_id = version.id
                WHERE challenge.id = ?
                  AND challenge.current_published_version_id = ?
                  AND challenge.lifecycle_state = 'active'
                  AND challenge.is_active = true
                  AND challenge.status = 'published'
                  AND version.state = 'published'
                SQL, [$challenge->id, $expectedVersionId]);

            if (! $definition) {
                return new CtfGradingOutcome(CtfGradingOutcome::UNAVAILABLE);
            }

            $verifierBytes = hex2bin((string) $definition->verifier_hex);
            if ($verifierBytes === false) {
                throw new CtfGradingUnavailableException('CTF grading is unavailable because verifier storage is invalid.');
            }

            $correct = $this->verifier->verify(
                (string) $definition->verifier_algorithm,
                (string) $definition->normalization_version,
                $definition->verification_key_version === null ? null : (int) $definition->verification_key_version,
                $verifierBytes,
                (bool) $definition->requires_rekey,
                $candidate,
            );

            $gradingVersion = 'ctf-hmac-sha256-v1';
            $grader->table('ctf_attempts')->insert([
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'challenge_version_id' => $definition->version_id,
                'outcome' => $correct ? 'correct' : 'incorrect',
                'submitted_at' => now(),
                'grading_version' => $gradingVersion,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $attemptId = (int) $grader->scalar("SELECT currval('ctf_attempts_id_seq')");

            if (! $correct) {
                return new CtfGradingOutcome(CtfGradingOutcome::INCORRECT, attemptId: $attemptId);
            }

            $result = $grader->selectOne(<<<'SQL'
                INSERT INTO ctf_solves (
                    tenant_id, user_id, challenge_id, challenge_version_id,
                    awarded_points_snapshot, grading_version, provenance,
                    solved_at, created_at, updated_at
                ) VALUES (?, ?, ?, ?, ?, ?, 'authoritative_runtime', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
                ON CONFLICT (tenant_id, user_id, challenge_id) DO NOTHING
                RETURNING id
                SQL, [
                $user->tenant_id,
                $user->id,
                $definition->challenge_id,
                $definition->version_id,
                $definition->points,
                $gradingVersion,
            ]);

            if ($result) {
                $resultId = (int) $result->id;
                $grader->table('audit_logs')->insert([
                    'tenant_id' => $user->tenant_id,
                    'actor_user_id' => $user->id,
                    'action' => 'ctf.result.created',
                    'subject_type' => CtfSolve::class,
                    'subject_id' => (string) $resultId,
                    'properties' => json_encode([
                        'challenge_id' => (int) $definition->challenge_id,
                        'challenge_version_id' => (int) $definition->version_id,
                        'awarded_points_snapshot' => (int) $definition->points,
                    ], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);

                return new CtfGradingOutcome(CtfGradingOutcome::SOLVED, $attemptId, $resultId);
            }

            $canonical = $grader->table('ctf_solves')
                ->where('tenant_id', $user->tenant_id)
                ->where('user_id', $user->id)
                ->where('challenge_id', $challenge->id)
                ->first(['id']);
            if (! $canonical) {
                throw new CtfGradingUnavailableException('CTF grading could not reconcile the canonical Result.');
            }

            return new CtfGradingOutcome(
                CtfGradingOutcome::RECONCILED,
                $attemptId,
                (int) $canonical->id,
            );
        }, 3);
    }
}
