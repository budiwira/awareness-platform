<?php

namespace App\Support\Ctf;

final class CtfCategory
{
    /** @var array<string, string> */
    private const CANONICAL = [
        'web_security' => 'Web Security',
        'log_analysis' => 'Log Analysis',
        'forensics' => 'Forensics',
        'network_security' => 'Network Security',
        'code_analysis' => 'Code Analysis',
        'basic_cryptography' => 'Basic Cryptography',
        'osint' => 'OSINT',
        'security_investigation' => 'Security Investigation',
    ];

    /** @var array<string, string> */
    private const LEGACY_TO_CANONICAL = [
        'web' => 'web_security',
        'phishing' => 'security_investigation',
        'password' => 'security_investigation',
        'social_engineering' => 'security_investigation',
        'general' => 'security_investigation',
        'investigation' => 'security_investigation',
        'malware' => 'security_investigation',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CANONICAL);
    }

    /** @return list<array{key: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            static fn (string $key, string $label): array => ['key' => $key, 'label' => $label],
            array_keys(self::CANONICAL),
            array_values(self::CANONICAL),
        );
    }

    public static function canonicalKey(string $category): string
    {
        return array_key_exists($category, self::CANONICAL)
            ? $category
            : (self::LEGACY_TO_CANONICAL[$category] ?? $category);
    }

    public static function isCompatiblePersistedValue(string $category): bool
    {
        return array_key_exists($category, self::CANONICAL)
            || array_key_exists($category, self::LEGACY_TO_CANONICAL);
    }

    public static function label(string $category): string
    {
        $canonical = self::canonicalKey($category);

        return self::CANONICAL[$canonical] ?? str($category)->replace('_', ' ')->title()->toString();
    }
}
