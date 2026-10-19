<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;

class CtfLearningService
{
    public function __construct(private readonly UserAccessManager $access) {}

    /** @return array<string, mixed> */
    public function revealHint(User $actor, int $challengeId, int $versionId, int $hintId): array
    {
        if (! $this->canUseCtf($actor)) {
            return ['status' => 'access_denied'];
        }

        return DB::transaction(function (ConnectionInterface $db) use ($actor, $challengeId, $versionId, $hintId): array {
            $this->setActorContext($db, $actor);
            $result = $db->selectOne(
                'SELECT public.reveal_ctf_hint(?, ?, ?) AS payload',
                [$challengeId, $versionId, $hintId],
            );

            return $this->decodePayload($result?->payload);
        }, 3);
    }

    /** @return array<string, mixed> */
    public function challengeProjection(User $actor, int $challengeId): array
    {
        if (! $this->canUseCtf($actor)) {
            return ['status' => 'access_denied'];
        }

        return DB::transaction(function (ConnectionInterface $db) use ($actor, $challengeId): array {
            $this->setActorContext($db, $actor);
            $result = $db->selectOne(
                'SELECT public.ctf_learner_challenge_projection(?) AS payload',
                [$challengeId],
            );

            return $this->decodePayload($result?->payload);
        });
    }

    /** @return array<string, mixed> */
    public function postSolveReview(User $actor, int $challengeId): array
    {
        if (! $this->canUseCtf($actor)) {
            return ['status' => 'access_denied'];
        }

        return DB::transaction(function (ConnectionInterface $db) use ($actor, $challengeId): array {
            $this->setActorContext($db, $actor);
            $result = $db->selectOne(
                'SELECT public.ctf_post_solve_review(?) AS payload',
                [$challengeId],
            );

            return $this->decodePayload($result?->payload);
        });
    }

    private function canUseCtf(User $actor): bool
    {
        return $actor->is_active
            && $actor->isUser()
            && $actor->tenant_id !== null
            && $actor->tenant !== null
            && $this->access->hasFeatureAccess($actor, 'ctf');
    }

    private function setActorContext(ConnectionInterface $db, User $actor): void
    {
        $db->select(
            "SELECT set_config('app.tenant_id', ?, true), set_config('app.user_id', ?, true), set_config('app.role', 'user', true)",
            [(string) $actor->tenant_id, (string) $actor->id],
        );
    }

    /** @return array<string, mixed> */
    private function decodePayload(mixed $payload): array
    {
        if (! is_string($payload) || $payload === '') {
            throw new RuntimeException('CTF learning boundary returned an invalid payload.');
        }

        try {
            $decoded = json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('CTF learning boundary returned malformed JSON.', previous: $exception);
        }

        if (! is_array($decoded) || ! isset($decoded['status']) || ! is_string($decoded['status'])) {
            throw new RuntimeException('CTF learning boundary returned an invalid domain result.');
        }

        return $decoded;
    }
}
