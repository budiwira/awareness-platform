<?php

namespace App\Support\Scoring;

final class CtfAwarenessContribution
{
    public function __construct(
        public readonly int $user_id,
        public readonly int $challenge_id,
        public readonly int $awareness_score_weight,
    ) {}
}
