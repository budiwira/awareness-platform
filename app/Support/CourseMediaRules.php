<?php

namespace App\Support;

final class CourseMediaRules
{
    /** @var array<string, int> */
    public const MAX_BYTES = [
        'image' => 10 * 1024 * 1024,
        'poster' => 10 * 1024 * 1024,
        'video' => 500 * 1024 * 1024,
        'caption' => 2 * 1024 * 1024,
    ];

    /** @var array<string, array<string, string>> */
    public const MIME_EXTENSIONS = [
        'image' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
        'poster' => ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'],
        'video' => ['video/mp4' => 'mp4', 'video/webm' => 'webm'],
        'caption' => ['text/vtt' => 'vtt', 'text/plain' => 'vtt'],
    ];

    public static function extension(string $kind, string $mimeType): ?string
    {
        return self::MIME_EXTENSIONS[$kind][$mimeType] ?? null;
    }
}
