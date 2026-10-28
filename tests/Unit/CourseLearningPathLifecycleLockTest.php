<?php

use App\Services\LearningPathLifecycleLock;
use Tests\TestCase;

uses(TestCase::class);

it('requires an active transaction before attempting a Learning Path lifecycle lock', function () {
    expect(fn () => app(LearningPathLifecycleLock::class)->lock(1))
        ->toThrow(LogicException::class, 'require an active database transaction')
        ->and(LearningPathLifecycleLock::ADVISORY_LOCK_NAMESPACE)->toBe(0x4C505448);
});
