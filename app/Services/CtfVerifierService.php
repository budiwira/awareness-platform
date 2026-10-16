<?php

namespace App\Services;

use App\Exceptions\CtfGradingUnavailableException;
use App\Support\Ctf\CtfFlagNormalizer;
use Illuminate\Support\Facades\Hash;

class CtfVerifierService
{
    public function verify(
        string $algorithm,
        string $normalizationVersion,
        ?int $keyVersion,
        string $verifier,
        bool $requiresRekey,
        string $versionProvenance,
        string $candidate,
    ): bool {
        return match ($algorithm) {
            'legacy-bcrypt' => $this->verifyLegacy(
                $normalizationVersion,
                $keyVersion,
                $verifier,
                $requiresRekey,
                $versionProvenance,
                $candidate,
            ),
            'hmac-sha256' => $this->verifyHmac(
                $normalizationVersion,
                $keyVersion,
                $verifier,
                $requiresRekey,
                $candidate,
            ),
            default => throw new CtfGradingUnavailableException('CTF grading is unavailable for this verifier contract.'),
        };
    }

    private function verifyLegacy(
        string $normalizationVersion,
        ?int $keyVersion,
        string $verifier,
        bool $requiresRekey,
        string $versionProvenance,
        string $candidate,
    ): bool {
        if ($normalizationVersion !== CtfFlagNormalizer::LEGACY_VERSION
            || $keyVersion !== null
            || ! $requiresRekey
            || $versionProvenance !== 'legacy_snapshot') {
            throw new CtfGradingUnavailableException('CTF grading is unavailable for this legacy verifier contract.');
        }

        return Hash::check(CtfFlagNormalizer::legacy($candidate), $verifier);
    }

    private function verifyHmac(
        string $normalizationVersion,
        ?int $keyVersion,
        string $verifier,
        bool $requiresRekey,
        string $candidate,
    ): bool {
        if ($normalizationVersion !== CtfFlagNormalizer::CANONICAL_VERSION
            || $keyVersion === null
            || $keyVersion < 1
            || $requiresRekey) {
            throw new CtfGradingUnavailableException('CTF grading is unavailable for this canonical verifier contract.');
        }

        $key = config("ctf.verification.keys.{$keyVersion}");
        if (! is_string($key) || strlen($key) < 32) {
            throw new CtfGradingUnavailableException('CTF grading is temporarily unavailable.');
        }

        $computed = hash_hmac('sha256', CtfFlagNormalizer::canonical($candidate), $key, true);

        return hash_equals($verifier, $computed);
    }
}
