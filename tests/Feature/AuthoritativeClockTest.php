<?php

use App\Support\AuthoritativeClock;
use Illuminate\Support\Carbon;

beforeEach(function (): void {
    @unlink(AuthoritativeClock::controlFilePath());
    putenv('COURSE_QA');
    Carbon::setTestNow('2026-11-02 08:00:00 UTC');
});

afterEach(function (): void {
    @unlink(AuthoritativeClock::controlFilePath());
    putenv('COURSE_QA');
    app()->instance('env', 'testing');
    Carbon::setTestNow();
});

function writeCourseClockControl(mixed $payload): void
{
    $path = AuthoritativeClock::controlFilePath();
    if (! is_dir(dirname($path))) {
        mkdir(dirname($path), 0775, true);
    }

    file_put_contents($path, json_encode($payload, JSON_THROW_ON_ERROR));
}

it('applies a bounded offset only in an explicit Course QA environment', function (): void {
    putenv('COURSE_QA=1');
    writeCourseClockControl(['offset_seconds' => 7201]);

    expect(app(AuthoritativeClock::class)->now()->toIso8601String())
        ->toBe('2026-11-02T10:00:01+00:00');
});

it('fails closed when the Course QA marker is absent', function (): void {
    writeCourseClockControl(['offset_seconds' => 7201]);

    expect(app(AuthoritativeClock::class)->now()->toIso8601String())
        ->toBe('2026-11-02T08:00:00+00:00');
});

it('fails closed outside an automated test environment', function (): void {
    putenv('COURSE_QA=1');
    app()->instance('env', 'production');
    writeCourseClockControl(['offset_seconds' => 7201]);

    expect(app(AuthoritativeClock::class)->now()->toIso8601String())
        ->toBe('2026-11-02T08:00:00+00:00');
});

it('ignores malformed and out of bounds clock controls', function (mixed $payload): void {
    putenv('COURSE_QA=1');
    writeCourseClockControl($payload);

    expect(app(AuthoritativeClock::class)->now()->toIso8601String())
        ->toBe('2026-11-02T08:00:00+00:00');
})->with([
    'negative' => [['offset_seconds' => -1]],
    'over one day' => [['offset_seconds' => 86401]],
    'non integer' => [['offset_seconds' => '7201']],
    'missing offset' => [[]],
]);
