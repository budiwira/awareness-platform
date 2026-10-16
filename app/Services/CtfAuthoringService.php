<?php

namespace App\Services;

use App\Models\CtfChallenge;
use App\Models\CtfChallengeVersion;
use App\Models\User;
use App\Support\Ctf\CtfFlagNormalizer;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class CtfAuthoringService
{
    private const CATEGORIES = ['general', 'phishing', 'password', 'social_engineering', 'web'];

    private const DIFFICULTIES = ['beginner', 'intermediate', 'advanced'];

    /** @param array<string, mixed> $data */
    public function create(User $actor, array $data): CtfChallenge
    {
        $this->authorize($actor);

        return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $data): CtfChallenge {
            $now = now();
            $challengeId = $db->table('ctf_challenges')->insertGetId([
                'title' => $data['title'],
                'description' => $data['description'] ?? null,
                'category' => $data['category'],
                'difficulty' => $data['difficulty'],
                'points' => $data['points'],
                'flag_hash' => null,
                'hint' => $data['hint'] ?? null,
                'is_active' => true,
                'status' => 'draft',
                'lifecycle_state' => 'active',
                'awareness_score_weight' => $data['points'],
                'awareness_score_enabled' => true,
                'created_by' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $versionId = $db->table('ctf_challenge_versions')->insertGetId([
                'challenge_id' => $challengeId,
                'version_number' => 1,
                'state' => 'draft',
                ...$this->content($data),
                'provenance' => 'authored',
                'created_by' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            if (isset($data['flag']) && is_string($data['flag']) && $data['flag'] !== '') {
                $this->writeVerifier($db, $versionId, $data['flag']);
            }
            $this->audit($db, $actor, 'ctf.challenge.created', $challengeId, ['version_id' => $versionId, 'version_number' => 1]);
            $this->audit($db, $actor, 'ctf.version.created', $challengeId, ['version_id' => $versionId, 'version_number' => 1]);

            return $this->challengeModel($db, $challengeId);
        });
    }

    /** @param array<string, mixed> $data */
    public function updateDraft(User $actor, int $challengeId, int $versionId, array $data): CtfChallengeVersion
    {
        $this->authorize($actor);

        return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId, $versionId, $data): CtfChallengeVersion {
            $this->lockedActiveChallenge($db, $challengeId);
            $version = $db->table('ctf_challenge_versions')
                ->where('id', $versionId)->where('challenge_id', $challengeId)->lockForUpdate()->first();
            if (! $version || $version->state !== 'draft') {
                throw ValidationException::withMessages(['version' => 'Hanya versi Draft yang dapat diubah.']);
            }

            $content = $this->content($data);
            $db->table('ctf_challenge_versions')->where('id', $versionId)->update([...$content, 'updated_at' => now()]);
            if (isset($data['flag']) && is_string($data['flag']) && $data['flag'] !== '') {
                $this->writeVerifier($db, $versionId, $data['flag']);
            }
            $this->audit($db, $actor, 'ctf.draft.updated', $challengeId, [
                'version_id' => $versionId,
                'version_number' => (int) $version->version_number,
                'flag_configuration_changed' => isset($data['flag']) && $data['flag'] !== '',
            ]);

            return $this->versionModel($db, $versionId);
        });
    }

    public function createDraft(User $actor, int $challengeId): CtfChallengeVersion
    {
        $this->authorize($actor);

        try {
            return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId): CtfChallengeVersion {
                $challenge = $this->lockedActiveChallenge($db, $challengeId);
                $existing = $db->table('ctf_challenge_versions')
                    ->where('challenge_id', $challengeId)->where('state', 'draft')->lockForUpdate()->first();
                if ($existing) {
                    return $this->versionModel($db, (int) $existing->id);
                }
                if ($challenge->current_published_version_id === null) {
                    throw ValidationException::withMessages(['version' => 'Challenge ini belum memiliki versi terbit untuk disalin.']);
                }
                $published = $db->table('ctf_challenge_versions')
                    ->where('id', $challenge->current_published_version_id)
                    ->where('challenge_id', $challengeId)->where('state', 'published')->lockForUpdate()->first();
                if (! $published) {
                    throw ValidationException::withMessages(['version' => 'Versi terbit saat ini tidak valid.']);
                }

                $number = (int) $db->table('ctf_challenge_versions')->where('challenge_id', $challengeId)->max('version_number') + 1;
                $now = now();
                $versionId = $db->table('ctf_challenge_versions')->insertGetId([
                    'challenge_id' => $challengeId,
                    'version_number' => $number,
                    'state' => 'draft',
                    'title' => $published->title,
                    'description' => $published->description,
                    'category' => $published->category,
                    'difficulty' => $published->difficulty,
                    'points' => $published->points,
                    'hint' => $published->hint,
                    'provenance' => 'authored',
                    'created_by' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $verifier = $db->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $published->id)->first([
                    'challenge_version_id', 'verifier_algorithm', 'normalization_version', 'verification_key_version', 'requires_rekey',
                ]);
                if ($verifier && $verifier->verifier_algorithm === 'hmac-sha256' && ! $verifier->requires_rekey) {
                    $db->select('SELECT public.clone_canonical_ctf_verifier(?, ?)', [$published->id, $versionId]);
                }
                $this->audit($db, $actor, 'ctf.version.created', $challengeId, [
                    'version_id' => $versionId,
                    'version_number' => $number,
                    'source_version_id' => (int) $published->id,
                ]);

                return $this->versionModel($db, $versionId);
            });
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23505') {
                $existing = $this->connection()->table('ctf_challenge_versions')
                    ->where('challenge_id', $challengeId)->where('state', 'draft')->first();
                if ($existing) {
                    return $this->versionModel($this->connection(), (int) $existing->id);
                }
            }
            throw $exception;
        }
    }

    public function publish(User $actor, int $challengeId, int $versionId, ?Closure $afterRetire = null): CtfChallengeVersion
    {
        $this->authorize($actor);

        return $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId, $versionId, $afterRetire): CtfChallengeVersion {
            $challenge = $this->lockedActiveChallenge($db, $challengeId);
            $draft = $db->table('ctf_challenge_versions')
                ->where('id', $versionId)->where('challenge_id', $challengeId)->lockForUpdate()->first();
            if (! $draft || $draft->state !== 'draft') {
                throw ValidationException::withMessages(['version' => 'Draft berubah atau sudah diterbitkan. Muat ulang halaman.']);
            }
            $this->assertPublishable($db, $draft);

            $oldId = $challenge->current_published_version_id ? (int) $challenge->current_published_version_id : null;
            if ($oldId !== null) {
                $old = $db->table('ctf_challenge_versions')->where('id', $oldId)->where('state', 'published')->lockForUpdate()->first();
                if (! $old || (int) $old->challenge_id !== $challengeId) {
                    throw ValidationException::withMessages(['version' => 'Versi terbit saat ini berubah. Muat ulang halaman.']);
                }
                $db->table('ctf_challenge_versions')->where('id', $oldId)->update(['state' => 'retired', 'retired_at' => now(), 'updated_at' => now()]);
                $this->audit($db, $actor, 'ctf.version.retired', $challengeId, ['version_id' => $oldId, 'replacement_version_id' => $versionId]);
            }

            if ($afterRetire) {
                $afterRetire();
            }

            $now = now();
            $db->table('ctf_challenge_versions')->where('id', $versionId)->update(['state' => 'published', 'published_at' => $now, 'updated_at' => $now]);
            $db->table('ctf_challenges')->where('id', $challengeId)->update([
                'current_published_version_id' => $versionId,
                'title' => $draft->title,
                'description' => $draft->description,
                'category' => $draft->category,
                'difficulty' => $draft->difficulty,
                'points' => $draft->points,
                'hint' => $draft->hint,
                'status' => 'published',
                'is_active' => true,
                'updated_at' => $now,
            ]);
            $this->audit($db, $actor, 'ctf.version.published', $challengeId, [
                'version_id' => $versionId,
                'version_number' => (int) $draft->version_number,
                'replaced_version_id' => $oldId,
            ]);

            return $this->versionModel($db, $versionId);
        });
    }

    public function archive(User $actor, int $challengeId): void
    {
        $this->authorize($actor);
        $this->connection()->transaction(function (ConnectionInterface $db) use ($actor, $challengeId): void {
            $challenge = $this->lockedActiveChallenge($db, $challengeId);
            $publishedId = $challenge->current_published_version_id ? (int) $challenge->current_published_version_id : null;
            if ($publishedId !== null) {
                $published = $db->table('ctf_challenge_versions')->where('id', $publishedId)->where('state', 'published')->lockForUpdate()->first();
                if (! $published) {
                    throw ValidationException::withMessages(['version' => 'Versi terbit saat ini tidak valid.']);
                }
                $db->table('ctf_challenge_versions')->where('id', $publishedId)->update(['state' => 'retired', 'retired_at' => now(), 'updated_at' => now()]);
                $this->audit($db, $actor, 'ctf.version.retired', $challengeId, ['version_id' => $publishedId, 'reason' => 'challenge_archived']);
            }
            $db->table('ctf_challenges')->where('id', $challengeId)->update([
                'lifecycle_state' => 'archived',
                'status' => 'archived',
                'is_active' => false,
                'current_published_version_id' => null,
                'archived_by' => $actor->id,
                'archived_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit($db, $actor, 'ctf.challenge.archived', $challengeId, ['retired_version_id' => $publishedId]);
        });
    }

    public function assertPublishable(ConnectionInterface $db, object $version): void
    {
        $issues = [];
        if (trim((string) $version->title) === '') {
            $issues['title'] = 'Judul wajib diisi sebelum terbit.';
        }
        if (! in_array($version->category, self::CATEGORIES, true)) {
            $issues['category'] = 'Kategori tidak valid.';
        }
        if (! in_array($version->difficulty, self::DIFFICULTIES, true)) {
            $issues['difficulty'] = 'Kesulitan tidak valid.';
        }
        if ((int) $version->points < 10 || (int) $version->points > 1000) {
            $issues['points'] = 'Poin harus antara 10 dan 1000.';
        }
        $verifier = $db->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $version->id)->first([
            'challenge_version_id', 'verifier_algorithm', 'normalization_version', 'verification_key_version', 'requires_rekey',
        ]);
        if (! $verifier
            || $verifier->verifier_algorithm !== 'hmac-sha256'
            || $verifier->normalization_version !== CtfFlagNormalizer::CANONICAL_VERSION
            || (int) $verifier->verification_key_version !== (int) config('ctf.verification.current_key_version')
            || $verifier->requires_rekey) {
            $issues['flag'] = 'Flag canonical HMAC wajib dikonfigurasi sebelum terbit.';
        }
        if ($issues !== []) {
            throw ValidationException::withMessages($issues);
        }
    }

    private function writeVerifier(ConnectionInterface $db, int $versionId, string $rawFlag): void
    {
        $keyVersion = (int) config('ctf.verification.current_key_version');
        $key = config("ctf.verification.keys.{$keyVersion}");
        if (! is_string($key) || strlen($key) < 32) {
            throw ValidationException::withMessages(['flag' => 'Kunci verifikasi CTF belum dikonfigurasi dengan aman.']);
        }
        $verifier = hash_hmac('sha256', CtfFlagNormalizer::canonical($rawFlag), $key, true);
        $exists = $db->table('ctf_challenge_version_verifiers')
            ->where('challenge_version_id', $versionId)
            ->first(['challenge_version_id']) !== null;
        if ($exists) {
            $db->statement(<<<'SQL'
                UPDATE ctf_challenge_version_verifiers
                SET verifier_algorithm = 'hmac-sha256',
                    normalization_version = 'ascii-trim-casefold-v1',
                    verification_key_version = ?,
                    verifier = decode(?, 'hex'),
                    requires_rekey = false,
                    updated_at = ?
                WHERE challenge_version_id = ?
            SQL, [$keyVersion, bin2hex($verifier), now(), $versionId]);
        } else {
            $db->statement(<<<'SQL'
                INSERT INTO ctf_challenge_version_verifiers
                    (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
                VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', ?, decode(?, 'hex'), false, ?, ?)
            SQL, [$versionId, $keyVersion, bin2hex($verifier), now(), now()]);
        }
    }

    private function lockedActiveChallenge(ConnectionInterface $db, int $challengeId): object
    {
        $challenge = $db->table('ctf_challenges')->where('id', $challengeId)->lockForUpdate()->first();
        if (! $challenge || $challenge->lifecycle_state !== 'active') {
            throw ValidationException::withMessages(['challenge' => 'Challenge arsip atau tidak tersedia tidak dapat diubah.']);
        }

        return $challenge;
    }

    /** @param array<string, mixed> $data */
    private function content(array $data): array
    {
        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'category' => $data['category'],
            'difficulty' => $data['difficulty'],
            'points' => $data['points'],
            'hint' => $data['hint'] ?? null,
        ];
    }

    /** @param array<string, mixed> $properties */
    private function audit(ConnectionInterface $db, User $actor, string $action, int $challengeId, array $properties): void
    {
        $db->table('audit_logs')->insert([
            'tenant_id' => null,
            'actor_user_id' => $actor->id,
            'action' => $action,
            'subject_type' => CtfChallenge::class,
            'subject_id' => (string) $challengeId,
            'properties' => json_encode($properties, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    private function challengeModel(ConnectionInterface $db, int $id): CtfChallenge
    {
        $row = (array) $db->table('ctf_challenges')->where('id', $id)->first();
        if ($row === []) {
            throw new RuntimeException('Challenge authoring result disappeared.');
        }

        return (new CtfChallenge)->setConnection('pgsql_ctf_authoring')->newFromBuilder($row);
    }

    private function versionModel(ConnectionInterface $db, int $id): CtfChallengeVersion
    {
        $row = (array) $db->table('ctf_challenge_versions')->where('id', $id)->first();
        if ($row === []) {
            throw new RuntimeException('ChallengeVersion authoring result disappeared.');
        }

        return (new CtfChallengeVersion)->setConnection('pgsql_ctf_authoring')->newFromBuilder($row);
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection('pgsql_ctf_authoring');
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->is_active && $actor->isSuperAdmin(), 403);
    }
}
