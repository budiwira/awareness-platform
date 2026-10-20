<?php

namespace App\Services;

use App\Exceptions\CtfGradingUnavailableException;
use App\Models\CtfEventChallenge;
use App\Models\User;
use App\Support\Ctf\CtfEventGradingOutcome;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use LogicException;

class CtfEventGradingService
{
    private const GRADING_VERSION = 'ctf-event-hmac-sha256-v1';

    public function __construct(private readonly CtfVerifierService $verifier) {}

    public function grade(User $actor, CtfEventChallenge $eventChallenge, string $candidate): CtfEventGradingOutcome
    {
        $grader = DB::connection('pgsql_ctf_grader');

        return $grader->transaction(function () use ($grader, $actor, $eventChallenge, $candidate): CtfEventGradingOutcome {
            $grader->select(
                'SELECT set_config(\'app.tenant_id\', ?, true), set_config(\'app.user_id\', ?, true), set_config(\'app.role\', ?, true)',
                [(string) $actor->tenant_id, (string) $actor->id, $actor->role->value],
            );

            $context = $this->decodeJsonResult(
                $grader->scalar('SELECT public.ctf_event_lock_submission(?::bigint)', [$eventChallenge->id]),
            );
            $status = (string) ($context['status'] ?? CtfEventGradingOutcome::UNAVAILABLE);
            if ($status === CtfEventGradingOutcome::ALREADY_SOLVED) {
                return new CtfEventGradingOutcome($status, solveId: $this->nullableInt($context['solve_id'] ?? null));
            }
            if ($status !== 'playable') {
                return new CtfEventGradingOutcome(
                    in_array($status, [CtfEventGradingOutcome::ACCESS_DENIED, CtfEventGradingOutcome::UNAVAILABLE], true)
                        ? $status
                        : CtfEventGradingOutcome::UNAVAILABLE,
                );
            }

            $limited = $this->consumeRateLimits($context);
            if ($limited !== null) {
                return $limited;
            }

            $definition = $grader->selectOne(
                'SELECT * FROM public.ctf_event_pinned_verifier(?::bigint)',
                [$eventChallenge->id],
            );
            if ($definition === null) {
                return new CtfEventGradingOutcome(CtfEventGradingOutcome::UNAVAILABLE);
            }

            $verifierBytes = hex2bin((string) $definition->verifier_hex);
            if ($verifierBytes === false) {
                throw new CtfGradingUnavailableException('CTF Event grading is unavailable because verifier storage is invalid.');
            }

            $correct = $this->verifier->verify(
                (string) $definition->verifier_algorithm,
                (string) $definition->normalization_version,
                $definition->verification_key_version === null ? null : (int) $definition->verification_key_version,
                $verifierBytes,
                (bool) $definition->requires_rekey,
                $candidate,
            );
            $candidate = '';
            $verifierBytes = '';

            $recorded = $this->decodeJsonResult($grader->scalar(
                'SELECT public.ctf_event_record_grade(?::bigint, ?::boolean, ?::text)',
                [$eventChallenge->id, $correct, self::GRADING_VERSION],
            ));

            return new CtfEventGradingOutcome(
                (string) ($recorded['status'] ?? CtfEventGradingOutcome::UNAVAILABLE),
                attemptId: $this->nullableInt($recorded['attempt_id'] ?? null),
                solveId: $this->nullableInt($recorded['solve_id'] ?? null),
            );
        }, 3);
    }

    /** @param array<string, mixed> $context */
    private function consumeRateLimits(array $context): ?CtfEventGradingOutcome
    {
        $limits = [
            $this->resolveLimit('ctf-event-actor-submissions', [
                (string) $context['tenant_id'],
                (int) $context['event_id'],
                (int) $context['actor_user_id'],
                (int) $context['event_challenge_id'],
            ]),
        ];
        if (($context['team_id'] ?? null) !== null) {
            $limits[] = $this->resolveLimit('ctf-event-team-submissions', [
                (string) $context['tenant_id'],
                (int) $context['event_id'],
                (int) $context['team_id'],
                (int) $context['event_challenge_id'],
            ]);
        }

        foreach ($limits as $limit) {
            if (RateLimiter::tooManyAttempts($limit->key, $limit->maxAttempts)) {
                return new CtfEventGradingOutcome(
                    CtfEventGradingOutcome::RATE_LIMITED,
                    retryAfter: RateLimiter::availableIn($limit->key),
                );
            }
        }
        foreach ($limits as $limit) {
            RateLimiter::hit($limit->key, $limit->decaySeconds);
        }

        return null;
    }

    /** @param array<int, string|int> $arguments */
    private function resolveLimit(string $name, array $arguments): Limit
    {
        $resolver = RateLimiter::limiter($name);
        $limit = $resolver ? $resolver(...$arguments) : null;
        if (! $limit instanceof Limit || ! is_string($limit->key) || $limit->key === '') {
            throw new LogicException("The named [{$name}] limiter is not configured correctly.");
        }

        return $limit;
    }

    /** @return array<string, mixed> */
    private function decodeJsonResult(mixed $value): array
    {
        if (! is_string($value)) {
            throw new CtfGradingUnavailableException('CTF Event grading returned an invalid secure-core response.');
        }
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new CtfGradingUnavailableException('CTF Event grading returned an invalid secure-core response.');
        }

        return $decoded;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int) $value;
    }
}
