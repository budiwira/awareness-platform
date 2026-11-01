<?php

namespace App\Services;

use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\User;
use App\Support\Ctf\CtfCategory;
use Illuminate\Support\Facades\DB;

class CtfEventRuntimeService
{
    /** @return list<array<string, mixed>> */
    public function events(User $actor): array
    {
        return DB::transaction(function () use ($actor): array {
            $this->setActorContext($actor);
            $decoded = $this->decode(DB::scalar('SELECT public.ctf_event_learner_list()'));

            return array_is_list($decoded) ? $decoded : [];
        });
    }

    /** @return array<string, mixed> */
    public function event(User $actor, CtfEvent $event): array
    {
        return DB::transaction(function () use ($actor, $event): array {
            $this->setActorContext($actor);
            $value = DB::scalar('SELECT public.ctf_event_learner_detail(?::bigint)', [$event->id]);
            abort_if($value === null, 404);
            $decoded = $this->decode($value);
            abort_if(array_is_list($decoded), 404);
            $decoded['challenges'] = array_map(static function (mixed $challenge): mixed {
                if (! is_array($challenge)) {
                    return $challenge;
                }

                $challenge['category_label'] = CtfCategory::label((string) ($challenge['category'] ?? ''));

                return $challenge;
            }, is_array($decoded['challenges'] ?? null) ? $decoded['challenges'] : []);

            return $decoded;
        });
    }

    /** @return array<string, mixed> */
    public function completedReview(User $actor, CtfEvent $event, CtfEventChallenge $eventChallenge): array
    {
        return DB::transaction(function () use ($actor, $event, $eventChallenge): array {
            $this->setActorContext($actor);
            $value = DB::scalar(
                'SELECT public.ctf_event_completed_review(?::bigint, ?::bigint)',
                [$event->id, $eventChallenge->id],
            );
            $decoded = $this->decode($value);
            abort_if(array_is_list($decoded) || ($decoded['status'] ?? null) !== 'available', 404);

            return $decoded;
        });
    }

    private function setActorContext(User $actor): void
    {
        DB::statement(
            'SELECT set_config(\'app.tenant_id\', ?, true), set_config(\'app.user_id\', ?, true), set_config(\'app.role\', ?, true)',
            [(string) $actor->tenant_id, (string) $actor->id, $actor->role->value],
        );
    }

    /** @return array<mixed> */
    private function decode(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
