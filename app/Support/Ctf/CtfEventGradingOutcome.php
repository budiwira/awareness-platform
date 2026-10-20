<?php

namespace App\Support\Ctf;

final readonly class CtfEventGradingOutcome
{
    public const SOLVED = 'solved';

    public const ALREADY_SOLVED = 'already_solved';

    public const INCORRECT = 'incorrect';

    public const RATE_LIMITED = 'rate_limited';

    public const UNAVAILABLE = 'unavailable';

    public const ACCESS_DENIED = 'access_denied';

    public function __construct(
        public string $status,
        public ?int $attemptId = null,
        public ?int $solveId = null,
        public ?int $retryAfter = null,
    ) {}
}
