<?php

namespace App\Services;

class VideoTelemetryCapability
{
    public function supportsAuthoritativeProgress(string $sourceType): bool
    {
        return $sourceType === 'private';
    }
}
