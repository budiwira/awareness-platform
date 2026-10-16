<?php

namespace App\Services;

use App\Support\Ctf\CtfFlagNormalizer;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

class CtfLegacyVerifierRekeyService
{
    public const REKEYED = 'rekeyed';

    public const MISMATCH = 'mismatch';

    public const ALREADY_REKEYED = 'already_rekeyed';

    public function rekey(int $challengeVersionId, string $rawFlag): string
    {
        $owner = DB::connection('pgsql_owner');
        $this->assertApprovedOwnerConnection($owner);

        $keyVersion = (int) config('ctf.verification.current_key_version');
        $key = config("ctf.verification.keys.{$keyVersion}");

        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('CTF verifier re-key refused: the configured dedicated verification key is missing or too short.');
        }

        return $owner->transaction(function () use ($owner, $challengeVersionId, $rawFlag, $keyVersion, $key): string {
            $verifier = $owner->selectOne(<<<'SQL'
                SELECT version.provenance,
                       verifier.verifier_algorithm,
                       verifier.normalization_version,
                       verifier.verification_key_version,
                       verifier.requires_rekey,
                       CASE
                           WHEN verifier.verifier_algorithm = 'legacy-bcrypt'
                           THEN convert_from(verifier.verifier, 'UTF8')
                           ELSE NULL
                       END AS legacy_verifier
                FROM ctf_challenge_versions version
                JOIN ctf_challenge_version_verifiers verifier
                  ON verifier.challenge_version_id = version.id
                WHERE version.id = ?
                FOR UPDATE OF verifier
                SQL, [$challengeVersionId]);

            if (! $verifier) {
                throw new RuntimeException('CTF verifier re-key refused: the ChallengeVersion verifier does not exist.');
            }

            if ($verifier->verifier_algorithm === 'hmac-sha256' && ! $verifier->requires_rekey) {
                return self::ALREADY_REKEYED;
            }

            if ($verifier->provenance !== 'legacy_snapshot'
                || $verifier->verifier_algorithm !== 'legacy-bcrypt'
                || $verifier->normalization_version !== CtfFlagNormalizer::LEGACY_VERSION
                || ! $verifier->requires_rekey) {
                throw new RuntimeException('CTF verifier re-key refused: verifier metadata is not an eligible legacy snapshot.');
            }

            if (! Hash::check(CtfFlagNormalizer::legacy($rawFlag), $verifier->legacy_verifier)) {
                return self::MISMATCH;
            }

            $canonical = CtfFlagNormalizer::canonical($rawFlag);
            $hmac = hash_hmac('sha256', $canonical, $key, true);

            $updated = $owner->affectingStatement(<<<'SQL'
                UPDATE ctf_challenge_version_verifiers
                SET verifier_algorithm = 'hmac-sha256',
                    normalization_version = 'ascii-trim-casefold-v1',
                    verification_key_version = ?,
                    verifier = decode(?, 'hex'),
                    requires_rekey = false,
                    updated_at = CURRENT_TIMESTAMP
                WHERE challenge_version_id = ?
                  AND verifier_algorithm = 'legacy-bcrypt'
                  AND requires_rekey = true
                SQL, [$keyVersion, bin2hex($hmac), $challengeVersionId]);

            if ($updated !== 1) {
                throw new RuntimeException('CTF verifier re-key failed closed because the verifier changed concurrently.');
            }

            return self::REKEYED;
        }, 3);
    }

    private function assertApprovedOwnerConnection(Connection $owner): void
    {
        $identity = $owner->selectOne('SELECT current_database() AS database, current_user AS username');
        $runtime = DB::connection('pgsql')->selectOne('SELECT current_database() AS database');
        $configuredOwner = (string) config('database.connections.pgsql_owner.username');

        if (! $identity
            || ! in_array($identity->database, ['awareness_testing', 'awareness_e2e', 'awareness_dev'], true)
            || $runtime->database !== $identity->database
            || $identity->username !== $configuredOwner) {
            throw new RuntimeException('CTF verifier re-key refused: runtime and owner identities must match an approved SecurAware database and configured owner role.');
        }
    }
}
