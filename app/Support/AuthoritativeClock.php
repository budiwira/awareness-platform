<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use JsonException;

final class AuthoritativeClock
{
    public const CONTROL_FILE = 'framework/testing/course-e2e-clock.json';

    private const MAX_OFFSET_SECONDS = 86400;

    public function now(): Carbon
    {
        $now = now();

        if (! app()->environment(['testing', 'e2e']) || getenv('COURSE_QA') !== '1') {
            return $now;
        }

        $offset = $this->controlledOffsetSeconds();

        return $offset === 0 ? $now : $now->copy()->addSeconds($offset);
    }

    public static function controlFilePath(): string
    {
        return storage_path(self::CONTROL_FILE);
    }

    private function controlledOffsetSeconds(): int
    {
        $path = self::controlFilePath();
        if (! is_file($path)) {
            return 0;
        }

        try {
            $control = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return 0;
        }

        $offset = is_array($control) ? ($control['offset_seconds'] ?? null) : null;

        return is_int($offset) && $offset >= 0 && $offset <= self::MAX_OFFSET_SECONDS ? $offset : 0;
    }
}
