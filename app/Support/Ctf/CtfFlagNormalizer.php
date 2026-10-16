<?php

namespace App\Support\Ctf;

use InvalidArgumentException;

final class CtfFlagNormalizer
{
    public const LEGACY_VERSION = 'legacy-trim-casefold-v1';

    public const CANONICAL_VERSION = 'ascii-trim-casefold-v1';

    public static function legacy(string $flag): string
    {
        return strtolower(trim($flag));
    }

    public static function canonical(string $flag): string
    {
        $normalized = strtolower(trim($flag));

        if ($normalized === '' || preg_match('/[^\x20-\x7E]/', $normalized) === 1) {
            throw new InvalidArgumentException('The flag is not compatible with the canonical ASCII normalization contract.');
        }

        return $normalized;
    }
}
