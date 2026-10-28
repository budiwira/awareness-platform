<?php

use App\Services\CourseLifecycleLock;
use Tests\TestCase;

uses(TestCase::class);

it('requires an active transaction before attempting a lifecycle lock', function () {
    expect(fn () => app(CourseLifecycleLock::class)->lock(1))
        ->toThrow(LogicException::class, 'require an active database transaction')
        ->and(CourseLifecycleLock::ADVISORY_LOCK_NAMESPACE)->toBe(0x43525345);
});
