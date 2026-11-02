<?php

namespace App\Console\Commands;

use App\Enums\UserRole;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Ctf\CtfFlagNormalizer;
use App\Support\Database\DatabaseSafetyException;
use App\Support\Database\DestructiveDatabaseGuard;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CtfE2eFixture extends Command
{
    protected $signature = 'ctf:e2e-fixture';

    protected $description = 'Create deterministic CTF runtime browser fixtures in awareness_e2e only';

    public function handle(DestructiveDatabaseGuard $guard): int
    {
        try {
            $guard->assertApproved('awareness_e2e');
        } catch (DatabaseSafetyException $exception) {
            $this->error("Safety refusal: {$exception->getMessage()}");

            return static::FAILURE;
        }

        $database = config('database.connections.'.config('database.default').'.database');
        if (! app()->environment('e2e') || $database !== 'awareness_e2e') {
            $this->error("Safety refusal: CTF E2E fixture requires APP_ENV=e2e and DB_DATABASE=awareness_e2e (received {$database}).");

            return static::FAILURE;
        }

        $key = config('ctf.verification.keys.1');
        if (! is_string($key) || strlen($key) < 32) {
            $this->error('Safety refusal: an isolated CTF E2E verification key is required.');

            return static::FAILURE;
        }

        DB::setDefaultConnection('pgsql_owner');
        $tenant = Tenant::updateOrCreate(
            ['slug' => 'ctf-e2e'],
            ['name' => 'CTF E2E Organization'],
        );
        $package = Package::updateOrCreate(
            ['slug' => 'ctf-e2e'],
            [
                'name' => 'CTF E2E', 'price_monthly' => 0, 'max_users' => 100,
                'features' => ['ctf'], 'includes_all_modules' => false, 'is_active' => true,
            ],
        );
        Subscription::updateOrCreate(
            ['tenant_id' => $tenant->id],
            ['package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()],
        );
        $learner = User::updateOrCreate(
            ['email' => 'ctf-learner@e2e.local'],
            ['name' => 'CTF E2E Learner', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true, 'show_on_leaderboard' => true],
        );
        $secondLearner = User::updateOrCreate(
            ['email' => 'ctf-second-learner@e2e.local'],
            ['name' => 'CTF E2E Second Learner', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true, 'show_on_leaderboard' => true],
        );
        $noResultLearner = User::updateOrCreate(
            ['email' => 'ctf-leaderboard-no-result@e2e.local'],
            ['name' => 'Learner Tanpa Hasil', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true, 'show_on_leaderboard' => true],
        );
        $optedOutLearner = User::updateOrCreate(
            ['email' => 'ctf-leaderboard-opt-out@e2e.local'],
            ['name' => 'Learner Privat', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true, 'show_on_leaderboard' => false],
        );
        $privateAnalyticsLearners = collect(range(1, 3))->map(fn (int $number): User => User::updateOrCreate(
            ['email' => "ctf-analytics-private-{$number}@e2e.local"],
            ['name' => "CTF Analytics Private Learner {$number}", 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $tenant->id, 'is_active' => true, 'show_on_leaderboard' => false],
        ));
        $analyticsAdmin = User::updateOrCreate(
            ['email' => 'ctf-analytics-admin@e2e.local'],
            ['name' => 'CTF Analytics Admin', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'tenant_id' => $tenant->id, 'is_active' => true],
        );

        $emptyAnalyticsTenant = Tenant::updateOrCreate(
            ['slug' => 'ctf-e2e-empty'],
            ['name' => 'CTF E2E Empty Analytics'],
        );
        Subscription::updateOrCreate(
            ['tenant_id' => $emptyAnalyticsTenant->id],
            ['package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()],
        );
        $emptyAnalyticsAdmin = User::updateOrCreate(
            ['email' => 'ctf-analytics-empty-admin@e2e.local'],
            ['name' => 'CTF Empty Analytics Admin', 'password' => 'password', 'role' => UserRole::TenantAdmin, 'tenant_id' => $emptyAnalyticsTenant->id, 'is_active' => true],
        );
        User::updateOrCreate(
            ['email' => 'ctf-analytics-empty-learner@e2e.local'],
            ['name' => 'CTF Empty Analytics Learner', 'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $emptyAnalyticsTenant->id, 'is_active' => true, 'show_on_leaderboard' => false],
        );

        $owner = DB::connection('pgsql_owner');
        $databaseNow = CarbonImmutable::parse((string) $owner->scalar('SELECT CURRENT_TIMESTAMP'));
        $eventIds = $owner->table('ctf_events')->where('tenant_id', $tenant->id)->pluck('id');
        if ($eventIds->isNotEmpty()) {
            $owner->statement('ALTER TABLE ctf_event_attempts DISABLE TRIGGER ctf_event_attempts_immutable');
            $owner->statement('ALTER TABLE ctf_event_solves DISABLE TRIGGER ctf_event_solves_immutable');
            $owner->statement('ALTER TABLE ctf_event_challenges DISABLE TRIGGER ctf_event_challenges_draft_only');
            $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
            try {
                foreach (['ctf_event_solves', 'ctf_event_attempts', 'ctf_event_team_members', 'ctf_event_teams', 'ctf_event_participants', 'ctf_event_challenges'] as $table) {
                    $owner->table($table)->whereIn('event_id', $eventIds)->delete();
                }
                $owner->table('ctf_events')->whereIn('id', $eventIds)->delete();
            } finally {
                $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
                $owner->statement('ALTER TABLE ctf_event_challenges ENABLE TRIGGER ctf_event_challenges_draft_only');
                $owner->statement('ALTER TABLE ctf_event_solves ENABLE TRIGGER ctf_event_solves_immutable');
                $owner->statement('ALTER TABLE ctf_event_attempts ENABLE TRIGGER ctf_event_attempts_immutable');
            }
        }
        $existingChallenges = $owner->table('ctf_challenges')
            ->where('title', 'CTF Authoritative E2E')
            ->orWhere('title', 'CTF Event Exact Version E2E')
            ->orWhere('title', 'like', 'CTF Authoring Browser %')
            ->orWhere('title', 'like', 'CTF Analytics Browser %')
            ->get();
        foreach ($existingChallenges as $existing) {
            $versionIds = $owner->table('ctf_challenge_versions')->where('challenge_id', $existing->id)->pluck('id');
            $owner->statement('ALTER TABLE ctf_attempts DISABLE TRIGGER ctf_attempts_immutable');
            $owner->statement('ALTER TABLE ctf_solves DISABLE TRIGGER ctf_solves_immutable');
            $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
            $owner->statement('ALTER TABLE ctf_challenge_version_hints DISABLE TRIGGER ctf_version_hints_draft_only');
            $owner->statement('ALTER TABLE ctf_challenge_version_reviews DISABLE TRIGGER ctf_version_reviews_draft_only');
            $owner->statement('ALTER TABLE ctf_hint_unlocks DISABLE TRIGGER ctf_hint_unlocks_immutable');
            try {
                $owner->table('audit_logs')->where('tenant_id', $tenant->id)->where('action', 'ctf.result.created')->delete();
                $owner->table('ctf_hint_unlocks')->where('challenge_id', $existing->id)->delete();
                $owner->table('ctf_solves')->where('challenge_id', $existing->id)->delete();
                $owner->table('ctf_attempts')->whereIn('challenge_version_id', $versionIds)->delete();
                $owner->table('ctf_challenge_version_reviews')->whereIn('challenge_version_id', $versionIds)->delete();
                $owner->table('ctf_challenge_version_hints')->whereIn('challenge_version_id', $versionIds)->delete();
                $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
                $owner->table('ctf_challenges')->where('id', $existing->id)->update(['current_published_version_id' => null]);
                $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
                $owner->table('ctf_challenges')->where('id', $existing->id)->delete();
            } finally {
                $owner->statement('ALTER TABLE ctf_hint_unlocks ENABLE TRIGGER ctf_hint_unlocks_immutable');
                $owner->statement('ALTER TABLE ctf_challenge_version_reviews ENABLE TRIGGER ctf_version_reviews_draft_only');
                $owner->statement('ALTER TABLE ctf_challenge_version_hints ENABLE TRIGGER ctf_version_hints_draft_only');
                $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
                $owner->statement('ALTER TABLE ctf_solves ENABLE TRIGGER ctf_solves_immutable');
                $owner->statement('ALTER TABLE ctf_attempts ENABLE TRIGGER ctf_attempts_immutable');
            }
        }

        $staleLeaderboardUserIds = $owner->table('users')
            ->where(function ($query): void {
                $query->where('email', 'like', 'ctf-leaderboard-top-%@e2e.local')
                    ->orWhere('email', 'ctf-leaderboard-foreign@e2e.local');
            })
            ->pluck('id');
        if ($staleLeaderboardUserIds->isNotEmpty()) {
            $owner->table('user_feature_access')->whereIn('user_id', $staleLeaderboardUserIds)->delete();
            $owner->table('users')->whereIn('id', $staleLeaderboardUserIds)->delete();
        }

        $candidate = 'FLAG{ctf_e2e_authoritative}';
        $challengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => 'CTF Authoritative E2E', 'description' => 'Validasi alur penilaian CTF yang aman.',
            'category' => 'web', 'difficulty' => 'beginner', 'is_active' => true, 'status' => 'published',
            'lifecycle_state' => 'active', 'awareness_score_weight' => 100, 'awareness_score_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'draft',
            'title' => 'CTF Authoritative E2E', 'description' => 'Validasi alur penilaian CTF yang aman.',
            'category' => 'web', 'difficulty' => 'beginner', 'points' => 240, 'review_required' => true, 'provenance' => 'authored',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([
            [1, 'Mulai dari konteks', '<p>Periksa sumber dan konteks challenge.</p>', 0],
            [2, 'Periksa pola', '<p>Bandingkan pola input dengan format flag.</p>', 1],
        ] as [$position, $title, $body, $threshold]) {
            $owner->table('ctf_challenge_version_hints')->insert([
                'challenge_version_id' => $versionId, 'position' => $position, 'title' => $title,
                'body_html' => $body, 'unlock_after_incorrect_attempts' => $threshold,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $owner->table('ctf_challenge_version_reviews')->insert([
            'challenge_version_id' => $versionId,
            'solution_explanation_html' => '<p>Flag yang benar diverifikasi oleh server.</p>',
            'security_concept_html' => '<p>Rahasia tidak pernah diputuskan oleh browser.</p>',
            'common_mistakes_html' => '<p>Mengandalkan validasi hanya di sisi klien.</p>',
            'remediation_html' => '<p>Gunakan verifikasi server dan evidence yang immutable.</p>',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $verifier = hash_hmac('sha256', CtfFlagNormalizer::canonical($candidate), $key, true);
        $owner->statement(<<<'SQL'
            INSERT INTO ctf_challenge_version_verifiers
                (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
            VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), false, now(), now())
            SQL, [$versionId, bin2hex($verifier)]);
        $owner->table('ctf_challenge_versions')->where('id', $versionId)->update([
            'state' => 'published', 'published_at' => now(), 'updated_at' => now(),
        ]);
        $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);

        $eventCandidate = 'FLAG{securaware-pay.example}';
        $eventChallengeId = $owner->table('ctf_challenges')->insertGetId([
            'title' => 'CTF Event Exact Version E2E', 'description' => 'Identitas mutable yang tidak boleh mengubah Event.',
            'category' => 'phishing', 'difficulty' => 'advanced', 'is_active' => true, 'status' => 'published',
            'lifecycle_state' => 'active', 'awareness_score_weight' => 100, 'awareness_score_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $eventVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $eventChallengeId, 'version_number' => 1, 'state' => 'draft',
            'title' => 'Investigasi Phishing Event',
            'description' => <<<'TEXT'
                Analisis email sintetis berikut dan tentukan domain tujuan yang mencurigakan.

                Dari: Tim Keuangan <billing@securaware.example>
                Balas-Ke: payments@securaware-pay.example
                Subjek: Tindakan segera: invoice INV-2048 tertunda
                Waktu: 2 November 2026, 09.14 WIB
                Tautan terlihat: https://portal.securaware.example/invoice/INV-2048
                Tujuan tautan: hxxps://securaware-pay.example/session/INV-2048
                Lampiran yang disebut: Invoice_November.html (nama simulasi; tidak ada berkas yang dapat dibuka)

                Pesan meminta penerima memverifikasi invoice dalam 30 menit. Bandingkan domain pengirim resmi dengan Balas-Ke dan tujuan tautan. Masukkan domain tujuan yang mencurigakan persis dalam format FLAG{domain}. Contoh format, bukan jawaban: FLAG{contoh.example}.
                TEXT,
            'category' => 'phishing', 'difficulty' => 'advanced', 'points' => 500,
            'review_required' => true, 'provenance' => 'authored',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner->table('ctf_challenge_version_reviews')->insert([
            'challenge_version_id' => $eventVersionId,
            'solution_explanation_html' => '<p>Domain tujuan securaware-pay.example berbeda dari domain resmi securaware.example dan juga digunakan pada alamat Balas-Ke. Kombinasi ini, urgensi 30 menit, serta nama lampiran HTML merupakan indikator phishing yang harus dilaporkan.</p>',
            'security_concept_html' => '<p>Validasi domain pengirim, Balas-Ke, tujuan tautan, urgensi, dan tipe lampiran sebelum mempercayai pesan.</p>',
            'common_mistakes_html' => '<p>Mengandalkan nama tampilan atau teks tautan tanpa memeriksa domain tujuan dan alamat Balas-Ke.</p>',
            'remediation_html' => '<p>Jangan membuka tautan atau lampiran. Laporkan pesan melalui kanal resmi dan verifikasi invoice langsung pada portal organisasi yang tepercaya.</p>',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $eventVerifier = hash_hmac('sha256', CtfFlagNormalizer::canonical($eventCandidate), $key, true);
        $owner->statement(<<<'SQL'
            INSERT INTO ctf_challenge_version_verifiers
                (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at)
            VALUES (?, 'hmac-sha256', 'ascii-trim-casefold-v1', 1, decode(?, 'hex'), false, now(), now())
            SQL, [$eventVersionId, bin2hex($eventVerifier)]);
        $owner->table('ctf_challenge_versions')->where('id', $eventVersionId)->update([
            'state' => 'retired', 'published_at' => now()->subDay(), 'retired_at' => now(), 'updated_at' => now(),
        ]);
        $eventCurrentVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $eventChallengeId, 'version_number' => 2, 'state' => 'published',
            'title' => 'Investigasi Phishing Event Versi Baru',
            'description' => 'Versi mandiri yang tidak boleh bocor ke Event.',
            'category' => 'investigation', 'difficulty' => 'beginner', 'points' => 10,
            'review_required' => true, 'provenance' => 'authored', 'published_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $owner->table('ctf_challenges')->where('id', $eventChallengeId)->update([
            'current_published_version_id' => $eventCurrentVersionId,
        ]);

        $createLearnerEvent = function (string $title, string $status, string $mode, \DateTimeInterface $startsAt, \DateTimeInterface $endsAt) use (
            $owner, $tenant, $analyticsAdmin, $learner, $secondLearner, $noResultLearner, $optedOutLearner,
            $privateAnalyticsLearners, $eventChallengeId, $eventVersionId, $databaseNow
        ): array {
            $eventId = $owner->table('ctf_events')->insertGetId([
                'tenant_id' => $tenant->id, 'mode' => $mode, 'title' => $title,
                'description' => 'Event pembelajaran CTF dengan otoritas server dan versi Challenge terkunci.',
                'status' => 'draft', 'starts_at' => $startsAt, 'ends_at' => $endsAt,
                'created_by' => $analyticsAdmin->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $pinnedChallengeId = $owner->table('ctf_event_challenges')->insertGetId([
                'tenant_id' => $tenant->id, 'event_id' => $eventId, 'challenge_id' => $eventChallengeId,
                'challenge_version_id' => $eventVersionId, 'points_snapshot' => 375, 'position' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $participantIds = [];
            $participants = $mode === 'team'
                ? [$learner, $secondLearner, $noResultLearner, $optedOutLearner, ...$privateAnalyticsLearners->take(2)->all()]
                : [$learner, $secondLearner, $noResultLearner];
            foreach ($participants as $participant) {
                $participantIds[$participant->id] = $owner->table('ctf_event_participants')->insertGetId([
                    'tenant_id' => $tenant->id, 'event_id' => $eventId, 'user_id' => $participant->id,
                    'added_by' => $analyticsAdmin->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $teamIds = [];
            if ($mode === 'team') {
                $groups = [
                    'Tim Garuda' => [$learner, $secondLearner],
                    'Tim Rajawali' => [$noResultLearner],
                    'Tim Cakra' => [$optedOutLearner, $privateAnalyticsLearners[0]],
                    'Tim Nusa' => [$privateAnalyticsLearners[1]],
                ];
                foreach ($groups as $name => $members) {
                    $teamId = $owner->table('ctf_event_teams')->insertGetId([
                        'tenant_id' => $tenant->id, 'event_id' => $eventId, 'name' => $name,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $teamIds[$name] = $teamId;
                    foreach ($members as $participant) {
                        $owner->table('ctf_event_team_members')->insert([
                            'tenant_id' => $tenant->id, 'event_id' => $eventId, 'team_id' => $teamId,
                            'participant_id' => $participantIds[$participant->id], 'added_by' => $analyticsAdmin->id,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            }

            $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
            try {
                $owner->table('ctf_events')->where('id', $eventId)->update([
                    'status' => $status,
                    'scheduled_at' => $databaseNow->subDay(), 'scheduled_by' => $analyticsAdmin->id,
                    'activated_at' => in_array($status, ['active', 'completed'], true) ? $databaseNow->subHours(3) : null,
                    'completed_at' => $status === 'completed' ? $databaseNow->subHours(2) : null,
                    'cancelled_at' => $status === 'cancelled' ? $databaseNow->subHour() : null,
                    'cancelled_by' => $status === 'cancelled' ? $analyticsAdmin->id : null,
                    'cancellation_reason' => $status === 'cancelled' ? 'Event dibatalkan untuk latihan boundary learner.' : null,
                    'updated_at' => now(),
                ]);
            } finally {
                $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
            }

            return [
                'eventId' => $eventId,
                'challengeId' => $pinnedChallengeId,
                'participantIds' => $participantIds,
                'teamIds' => $teamIds,
            ];
        };

        $scheduledEvent = $createLearnerEvent('Event Terjadwal: Siaga Phishing', 'scheduled', 'individual', $databaseNow->addHours(2), $databaseNow->addHours(4));
        foreach (range(1, 22) as $number) {
            $paginationLearner = User::updateOrCreate(
                ['email' => "ctf-pagination-{$number}@e2e.local"],
                [
                    'name' => sprintf('CTF Pagination Learner %02d', $number),
                    'password' => 'password',
                    'role' => UserRole::User,
                    'tenant_id' => $tenant->id,
                    'is_active' => true,
                    'show_on_leaderboard' => true,
                ],
            );
            $owner->table('ctf_event_participants')->insert([
                'tenant_id' => $tenant->id,
                'event_id' => $scheduledEvent['eventId'],
                'user_id' => $paginationLearner->id,
                'added_by' => $analyticsAdmin->id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
        $activeIndividualEvent = $createLearnerEvent('Event Aktif: Investigasi Individu', 'active', 'individual', $databaseNow->subHour(), $databaseNow->addHours(2));
        $activeTeamEvent = $createLearnerEvent('Event Aktif: Respons Team', 'active', 'team', $databaseNow->subHour(), $databaseNow->addHours(2));
        $completedEvent = $createLearnerEvent('Event Selesai: Review Exact Version', 'completed', 'individual', $databaseNow->subHours(4), $databaseNow->subHours(2));
        $cancelledEvent = $createLearnerEvent('Event Dibatalkan: Boundary Aman', 'cancelled', 'individual', $databaseNow->subHours(2), $databaseNow->addHour());

        $recordEventAttempt = function (array $event, User $actor, string $outcome, ?int $teamId = null) use ($owner, $tenant, $databaseNow): int {
            return $owner->table('ctf_event_attempts')->insertGetId([
                'tenant_id' => $tenant->id,
                'event_id' => $event['eventId'],
                'event_challenge_id' => $event['challengeId'],
                'participant_id' => $event['participantIds'][$actor->id],
                'actor_user_id' => $actor->id,
                'team_id' => $teamId,
                'outcome' => $outcome,
                'submitted_at' => $databaseNow->subMinutes(10),
                'grading_version' => 'event-analytics-e2e-v1',
                'created_at' => $databaseNow,
                'updated_at' => $databaseNow,
            ]);
        };
        $recordEventSolve = function (array $event, User $actor, ?int $teamId = null) use ($owner, $tenant, $databaseNow, $recordEventAttempt): void {
            $attemptId = $recordEventAttempt($event, $actor, 'correct', $teamId);
            $owner->table('ctf_event_solves')->insert([
                'tenant_id' => $tenant->id,
                'event_id' => $event['eventId'],
                'event_challenge_id' => $event['challengeId'],
                'participant_id' => $teamId === null ? $event['participantIds'][$actor->id] : null,
                'team_id' => $teamId,
                'solved_by_user_id' => $actor->id,
                'winning_attempt_id' => $attemptId,
                'awarded_points_snapshot' => 375,
                'solved_at' => $databaseNow->subMinutes(9),
                'grading_version' => 'event-analytics-e2e-v1',
                'provenance' => 'authoritative_event_runtime',
                'created_at' => $databaseNow,
                'updated_at' => $databaseNow,
            ]);
        };

        $recordEventSolve($activeIndividualEvent, $noResultLearner);
        $recordEventAttempt($activeIndividualEvent, $secondLearner, 'incorrect');
        $recordEventAttempt($activeIndividualEvent, $secondLearner, 'incorrect');

        $recordEventSolve($activeTeamEvent, $noResultLearner, $activeTeamEvent['teamIds']['Tim Rajawali']);
        $recordEventSolve($activeTeamEvent, $optedOutLearner, $activeTeamEvent['teamIds']['Tim Cakra']);
        $recordEventAttempt($activeTeamEvent, $privateAnalyticsLearners[1], 'incorrect', $activeTeamEvent['teamIds']['Tim Nusa']);

        $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
        try {
            $owner->table('ctf_events')->where('id', $cancelledEvent['eventId'])->update([
                'status' => 'active',
                'activated_at' => $databaseNow->subHours(2),
                'cancelled_at' => null,
                'cancelled_by' => null,
                'cancellation_reason' => null,
            ]);
        } finally {
            $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
        }
        $recordEventSolve($cancelledEvent, $noResultLearner);
        $recordEventAttempt($cancelledEvent, $secondLearner, 'incorrect');
        $owner->statement('ALTER TABLE ctf_events DISABLE TRIGGER ctf_events_lifecycle_guard');
        try {
            $owner->table('ctf_events')->where('id', $cancelledEvent['eventId'])->update([
                'status' => 'cancelled',
                'cancelled_at' => $databaseNow->subHour(),
                'cancelled_by' => $analyticsAdmin->id,
                'cancellation_reason' => 'Event dibatalkan setelah evidence parsial tersimpan.',
            ]);
        } finally {
            $owner->statement('ALTER TABLE ctf_events ENABLE TRIGGER ctf_events_lifecycle_guard');
        }

        $leaderboardSolvedAt = now()->startOfSecond();
        foreach (range(1, 20) as $rank) {
            $leaderboardUser = User::create([
                'email' => "ctf-leaderboard-top-{$rank}@e2e.local",
                'name' => "Security Learner {$rank}",
                'password' => 'password',
                'role' => UserRole::User,
                'tenant_id' => $tenant->id,
                'is_active' => true,
                'show_on_leaderboard' => true,
            ]);
            $owner->table('ctf_solves')->insert([
                'tenant_id' => $tenant->id,
                'user_id' => $leaderboardUser->id,
                'challenge_id' => $challengeId,
                'challenge_version_id' => $versionId,
                'awarded_points_snapshot' => 1000 - $rank,
                'grading_version' => 'e2e-fixture',
                'provenance' => 'authoritative_runtime',
                'solved_at' => $leaderboardSolvedAt->copy()->subDays(21 - $rank),
                'created_at' => $leaderboardSolvedAt,
                'updated_at' => $leaderboardSolvedAt,
            ]);
        }
        $analyticsLearners = [
            1 => $optedOutLearner,
            2 => $privateAnalyticsLearners[0],
            3 => $privateAnalyticsLearners[1],
            4 => $privateAnalyticsLearners[2],
            5 => $noResultLearner,
        ];

        $createAnalyticsChallenge = function (string $title, string $category, int $points, bool $retired = false) use ($owner, $leaderboardSolvedAt): array {
            $analyticsChallengeId = $owner->table('ctf_challenges')->insertGetId([
                'title' => $title, 'description' => 'Evidence agregat untuk browser analytics.',
                'category' => $category, 'difficulty' => 'intermediate', 'is_active' => true,
                'status' => 'published', 'lifecycle_state' => 'active', 'awareness_score_weight' => 1,
                'awareness_score_enabled' => false, 'created_at' => $leaderboardSolvedAt, 'updated_at' => $leaderboardSolvedAt,
            ]);
            $analyticsVersionId = $owner->table('ctf_challenge_versions')->insertGetId([
                'challenge_id' => $analyticsChallengeId, 'version_number' => 1, 'state' => $retired ? 'retired' : 'published',
                'title' => $title, 'description' => 'Evidence agregat untuk browser analytics.',
                'category' => $category, 'difficulty' => 'intermediate', 'points' => $points,
                'provenance' => 'authored', 'published_at' => $leaderboardSolvedAt,
                'retired_at' => $retired ? $leaderboardSolvedAt : null,
                'created_at' => $leaderboardSolvedAt, 'updated_at' => $leaderboardSolvedAt,
            ]);
            if (! $retired) {
                $owner->table('ctf_challenges')->where('id', $analyticsChallengeId)->update([
                    'current_published_version_id' => $analyticsVersionId,
                ]);
            }

            return [$analyticsChallengeId, $analyticsVersionId];
        };
        $recordAnalyticsAttempt = function (User $actor, int $analyticsVersionId, int $sequence) use ($owner, $tenant, $leaderboardSolvedAt): void {
            $submittedAt = $leaderboardSolvedAt->copy()->subMinutes(20 - $sequence);
            $owner->table('ctf_attempts')->insert([
                'tenant_id' => $tenant->id, 'user_id' => $actor->id,
                'challenge_version_id' => $analyticsVersionId, 'outcome' => 'incorrect',
                'submitted_at' => $submittedAt, 'grading_version' => 'e2e-fixture',
                'created_at' => $submittedAt, 'updated_at' => $submittedAt,
            ]);
        };
        $recordAnalyticsResult = function (User $actor, int $analyticsChallengeId, int $analyticsVersionId, int $points) use ($owner, $tenant, $leaderboardSolvedAt): void {
            $owner->table('ctf_solves')->insert([
                'tenant_id' => $tenant->id, 'user_id' => $actor->id,
                'challenge_id' => $analyticsChallengeId, 'challenge_version_id' => $analyticsVersionId,
                'awarded_points_snapshot' => $points, 'grading_version' => 'e2e-fixture',
                'provenance' => 'authoritative_runtime', 'solved_at' => $leaderboardSolvedAt,
                'created_at' => $leaderboardSolvedAt, 'updated_at' => $leaderboardSolvedAt,
            ]);
        };

        [$hardestChallengeId, $hardestV1Id] = $createAnalyticsChallenge('CTF Analytics Browser A', 'phishing', 100, true);
        $hardestV2Id = $owner->table('ctf_challenge_versions')->insertGetId([
            'challenge_id' => $hardestChallengeId, 'version_number' => 2, 'state' => 'published',
            'title' => 'CTF Analytics Browser A v2', 'description' => 'Replacement category evidence.',
            'category' => 'investigation', 'difficulty' => 'advanced', 'points' => 100,
            'provenance' => 'authored', 'published_at' => $leaderboardSolvedAt,
            'created_at' => $leaderboardSolvedAt, 'updated_at' => $leaderboardSolvedAt,
        ]);
        $owner->table('ctf_challenges')->where('id', $hardestChallengeId)->update([
            'current_published_version_id' => $hardestV2Id,
        ]);
        $recordAnalyticsAttempt($analyticsLearners[1], $hardestV1Id, 1);
        $recordAnalyticsAttempt($analyticsLearners[2], $hardestV1Id, 2);
        $recordAnalyticsAttempt($analyticsLearners[3], $hardestV2Id, 3);
        $recordAnalyticsAttempt($analyticsLearners[3], $hardestV2Id, 4);
        $recordAnalyticsAttempt($analyticsLearners[4], $hardestV2Id, 5);
        $recordAnalyticsAttempt($analyticsLearners[5], $hardestV2Id, 6);
        $recordAnalyticsResult($analyticsLearners[3], $hardestChallengeId, $hardestV2Id, 100);

        [$easierChallengeId, $easierVersionId] = $createAnalyticsChallenge('CTF Analytics Browser B', 'web', 80);
        foreach (range(1, 5) as $sequence) {
            $recordAnalyticsAttempt($analyticsLearners[$sequence], $easierVersionId, $sequence + 6);
            if ($sequence <= 4) {
                $recordAnalyticsResult($analyticsLearners[$sequence], $easierChallengeId, $easierVersionId, 80);
            }
        }

        [$limitedChallengeId, $limitedVersionId] = $createAnalyticsChallenge('CTF Analytics Browser C', 'forensics', 50);
        foreach (range(1, 4) as $sequence) {
            $recordAnalyticsAttempt($analyticsLearners[$sequence], $limitedVersionId, $sequence + 11);
        }
        $recordAnalyticsResult($analyticsLearners[1], $limitedChallengeId, $limitedVersionId, 50);

        $owner->table('ctf_solves')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $learner->id,
            'challenge_id' => $challengeId,
            'challenge_version_id' => $versionId,
            'awarded_points_snapshot' => 5,
            'grading_version' => 'e2e-fixture',
            'provenance' => 'authoritative_runtime',
            'solved_at' => $leaderboardSolvedAt,
            'created_at' => $leaderboardSolvedAt,
            'updated_at' => $leaderboardSolvedAt,
        ]);
        foreach (['incorrect', 'correct'] as $offset => $outcome) {
            $submittedAt = $leaderboardSolvedAt->copy()->subMinutes(2 - $offset);
            $owner->table('ctf_attempts')->insert([
                'tenant_id' => $tenant->id,
                'user_id' => $learner->id,
                'challenge_version_id' => $versionId,
                'outcome' => $outcome,
                'submitted_at' => $submittedAt,
                'grading_version' => 'e2e-fixture',
                'created_at' => $submittedAt,
                'updated_at' => $submittedAt,
            ]);
        }

        $owner->table('ctf_solves')->insert([
            'tenant_id' => $tenant->id,
            'user_id' => $optedOutLearner->id,
            'challenge_id' => $challengeId,
            'challenge_version_id' => $versionId,
            'awarded_points_snapshot' => 9999,
            'grading_version' => 'e2e-fixture',
            'provenance' => 'authoritative_runtime',
            'solved_at' => $leaderboardSolvedAt,
            'created_at' => $leaderboardSolvedAt,
            'updated_at' => $leaderboardSolvedAt,
        ]);

        $foreignTenant = Tenant::updateOrCreate(
            ['slug' => 'ctf-e2e-foreign'],
            ['name' => 'CTF E2E Foreign Organization'],
        );
        Subscription::updateOrCreate(
            ['tenant_id' => $foreignTenant->id],
            ['package_id' => $package->id, 'kind' => 'standard', 'status' => 'active', 'started_at' => now()],
        );
        $foreignLearner = User::create([
            'email' => 'ctf-leaderboard-foreign@e2e.local', 'name' => 'Foreign Tenant Champion',
            'password' => 'password', 'role' => UserRole::User, 'tenant_id' => $foreignTenant->id,
            'is_active' => true, 'show_on_leaderboard' => true,
        ]);
        $owner->table('ctf_solves')->insert([
            'tenant_id' => $foreignTenant->id,
            'user_id' => $foreignLearner->id,
            'challenge_id' => $challengeId,
            'challenge_version_id' => $versionId,
            'awarded_points_snapshot' => 424242,
            'grading_version' => 'e2e-fixture',
            'provenance' => 'authoritative_runtime',
            'solved_at' => $leaderboardSolvedAt,
            'created_at' => $leaderboardSolvedAt,
            'updated_at' => $leaderboardSolvedAt,
        ]);

        $directory = base_path('tests/e2e/.fixtures');
        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }
        file_put_contents($directory.'/ctf.json', json_encode([
            'platformAdminEmail' => 'superadmin@platform.local',
            'learnerEmail' => $learner->email,
            'secondLearnerEmail' => $secondLearner->email,
            'password' => 'password',
            'challengeId' => $challengeId,
            'versionId' => $versionId,
            'candidate' => $candidate,
            'eventCandidate' => $eventCandidate,
            'scheduledEventId' => $scheduledEvent['eventId'],
            'scheduledEventChallengeId' => $scheduledEvent['challengeId'],
            'activeIndividualEventId' => $activeIndividualEvent['eventId'],
            'activeIndividualEventChallengeId' => $activeIndividualEvent['challengeId'],
            'activeTeamEventId' => $activeTeamEvent['eventId'],
            'activeTeamEventChallengeId' => $activeTeamEvent['challengeId'],
            'completedEventId' => $completedEvent['eventId'],
            'completedEventChallengeId' => $completedEvent['challengeId'],
            'cancelledEventId' => $cancelledEvent['eventId'],
            'cancelledEventChallengeId' => $cancelledEvent['challengeId'],
            'points' => 240,
            'leaderboardOutsideEmail' => $learner->email,
            'leaderboardNoResultEmail' => $noResultLearner->email,
            'leaderboardOptOutEmail' => $optedOutLearner->email,
            'leaderboardForeignName' => $foreignLearner->name,
            'leaderboardForeignPoints' => 424242,
            'analyticsAdminEmail' => $analyticsAdmin->email,
            'eventAdminEmail' => $analyticsAdmin->email,
            'analyticsEmptyAdminEmail' => $emptyAnalyticsAdmin->email,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->info('CTF E2E fixture ready and repeatable.');

        return static::SUCCESS;
    }
}
