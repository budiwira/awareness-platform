<?php

namespace App\Console\Commands;

use App\Services\CtfLegacyVerifierRekeyService;
use Illuminate\Console\Command;

class RekeyLegacyCtfVerifier extends Command
{
    protected $signature = 'ctf:rekey-legacy-verifier {challenge_version_id : Legacy snapshot ChallengeVersion ID}';

    protected $description = 'Re-key one verified legacy CTF bcrypt answer into the dedicated canonical HMAC boundary';

    public function handle(CtfLegacyVerifierRekeyService $service): int
    {
        $challengeVersionId = filter_var(
            $this->argument('challenge_version_id'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        if (! $challengeVersionId) {
            $this->error('CTF verifier re-key refused: ChallengeVersion ID must be a positive integer.');

            return self::FAILURE;
        }

        $rawFlag = $this->secret('Enter the existing raw flag for verification');
        if (! is_string($rawFlag) || $rawFlag === '') {
            $this->error('CTF verifier re-key refused: no flag was provided.');

            return self::FAILURE;
        }

        $result = $service->rekey($challengeVersionId, $rawFlag);

        if ($result === CtfLegacyVerifierRekeyService::MISMATCH) {
            $this->error('Legacy verifier mismatch; no changes were made.');

            return self::FAILURE;
        }

        if ($result === CtfLegacyVerifierRekeyService::ALREADY_REKEYED) {
            $this->info('ChallengeVersion is already canonical; no changes were made.');

            return self::SUCCESS;
        }

        $this->info("ChallengeVersion {$challengeVersionId} verifier was re-keyed; no secret material was printed.");

        return self::SUCCESS;
    }
}
