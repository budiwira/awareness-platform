<?php

namespace App\Support\Ctf;

final readonly class CtfGradingOutcome
{
    public const SOLVED = 'solved';

    public const RECONCILED = 'reconciled';

    public const ALREADY_SOLVED = 'already_solved';

    public const INCORRECT = 'incorrect';

    public const RATE_LIMITED = 'rate_limited';

    public const UNAVAILABLE = 'unavailable';

    public const ACCESS_DENIED = 'access_denied';

    public function __construct(
        public string $status,
        public ?int $attemptId = null,
        public ?int $resultId = null,
        public ?int $retryAfter = null,
    ) {}
}
