<?php

use App\Models\Tenant;
use App\Models\User;
use App\Services\CtfAuthoringService;
use App\Support\Ctf\CtfCategory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Process\Process;

$GLOBALS['platform_ctf_user_ids'] = [];
$GLOBALS['platform_ctf_tenant_ids'] = [];

afterEach(function (): void {
    while (DB::connection()->transactionLevel() > 0) {
        DB::connection()->rollBack();
    }
    $owner = DB::connection('pgsql_owner');
    $challengeIds = $owner->table('ctf_challenges')->whereIn('created_by', $GLOBALS['platform_ctf_user_ids'])->pluck('id');
    $versionIds = $owner->table('ctf_challenge_versions')->whereIn('challenge_id', $challengeIds)->pluck('id');
    $owner->statement('ALTER TABLE ctf_challenge_versions DISABLE TRIGGER ctf_challenge_versions_immutable');
    $owner->statement('ALTER TABLE ctf_attempts DISABLE TRIGGER ctf_attempts_immutable');
    $owner->statement('ALTER TABLE ctf_solves DISABLE TRIGGER ctf_solves_immutable');
    $owner->statement('ALTER TABLE ctf_challenge_version_hints DISABLE TRIGGER ctf_version_hints_draft_only');
    $owner->statement('ALTER TABLE ctf_challenge_version_reviews DISABLE TRIGGER ctf_version_reviews_draft_only');
    $owner->statement('ALTER TABLE ctf_hint_unlocks DISABLE TRIGGER ctf_hint_unlocks_immutable');
    try {
        $owner->table('ctf_hint_unlocks')->whereIn('challenge_id', $challengeIds)->delete();
        $owner->table('ctf_challenge_version_reviews')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenge_version_hints')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_solves')->whereIn('challenge_id', $challengeIds)->delete();
        $owner->table('ctf_attempts')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenge_version_verifiers')->whereIn('challenge_version_id', $versionIds)->delete();
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->update(['current_published_version_id' => null]);
        $owner->table('ctf_challenge_versions')->whereIn('id', $versionIds)->delete();
        $owner->table('audit_logs')->whereIn('subject_id', $challengeIds->map(fn ($id) => (string) $id))->delete();
        $owner->table('ctf_challenges')->whereIn('id', $challengeIds)->delete();
    } finally {
        $owner->statement('ALTER TABLE ctf_hint_unlocks ENABLE TRIGGER ctf_hint_unlocks_immutable');
        $owner->statement('ALTER TABLE ctf_challenge_version_reviews ENABLE TRIGGER ctf_version_reviews_draft_only');
        $owner->statement('ALTER TABLE ctf_challenge_version_hints ENABLE TRIGGER ctf_version_hints_draft_only');
        $owner->statement('ALTER TABLE ctf_solves ENABLE TRIGGER ctf_solves_immutable');
        $owner->statement('ALTER TABLE ctf_attempts ENABLE TRIGGER ctf_attempts_immutable');
        $owner->statement('ALTER TABLE ctf_challenge_versions ENABLE TRIGGER ctf_challenge_versions_immutable');
    }
    User::on('pgsql_owner')->whereIn('id', $GLOBALS['platform_ctf_user_ids'])->forceDelete();
    Tenant::on('pgsql_owner')->whereIn('id', $GLOBALS['platform_ctf_tenant_ids'])->delete();
    $GLOBALS['platform_ctf_user_ids'] = [];
    $GLOBALS['platform_ctf_tenant_ids'] = [];
});

function committedCtfUser(string $role): User
{
    if ($role === 'super_admin') {
        $user = User::factory()->superAdmin()->make();
    } else {
        $tenant = Tenant::factory()->make();
        $tenant->setConnection('pgsql_owner');
        $tenant->save();
        $GLOBALS['platform_ctf_tenant_ids'][] = $tenant->id;
        $user = User::factory()->make(['role' => $role, 'tenant_id' => $tenant->id]);
    }
    $user->setConnection('pgsql_owner');
    $user->save();
    $GLOBALS['platform_ctf_user_ids'][] = $user->id;

    return $user;
}

function ctfContent(array $overrides = []): array
{
    return [...[
        'title' => 'Jejak Phishing',
        'description' => 'Temukan indikator phishing pada artefak yang diberikan.',
        'category' => 'security_investigation',
        'difficulty' => 'beginner',
        'points' => 100,
        'hints' => [],
        'review' => [
            'solution_explanation_html' => '<p>Periksa sumber artefak dan validasi indikatornya.</p>',
            'security_concept_html' => '<p>Validasi identitas mengurangi risiko phishing.</p>',
            'common_mistakes_html' => null,
            'remediation_html' => '<p>Gunakan kanal terverifikasi dan laporkan pesan mencurigakan.</p>',
        ],
    ], ...$overrides];
}

test('platform admin creates stable challenge and authored draft v1 with canonical verifier', function () {
    $admin = committedCtfUser('super_admin');
    $rawFlag = 'FLAG{CTF-1D-CREATE-MARKER}';
    $response = $this->actingAs($admin)->post(route('platform.ctf.store'), ctfContent(['flag' => $rawFlag]));
    $owner = DB::connection('pgsql_owner');
    $challenge = $owner->table('ctf_challenges')->where('title', 'Jejak Phishing')->first();
    $version = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $verifier = $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $version->id)->first();

    $response->assertRedirect(route('platform.ctf.edit', $challenge->id));
    expect($challenge->current_published_version_id)->toBeNull()
        ->and($challenge->lifecycle_state)->toBe('active')
        ->and($version->version_number)->toBe(1)
        ->and($version->state)->toBe('draft')
        ->and($version->review_required)->toBeTrue()
        ->and($version->hint)->toBeNull()
        ->and($challenge->hint)->toBeNull()
        ->and($version->provenance)->toBe('authored')
        ->and($verifier->verifier_algorithm)->toBe('hmac-sha256')
        ->and($verifier->normalization_version)->toBe('ascii-trim-casefold-v1')
        ->and($verifier->verification_key_version)->toBe(1)
        ->and($verifier->requires_rekey)->toBeFalse()
        ->and($owner->table('audit_logs')->where('properties', 'like', "%{$rawFlag}%")->exists())->toBeFalse();
});

test('platform authoring accepts only canonical categories while legacy labels remain readable', function () {
    $admin = committedCtfUser('super_admin');

    $this->actingAs($admin)
        ->post(route('platform.ctf.store'), ctfContent(['category' => 'phishing', 'flag' => 'FLAG{legacy-category}']))
        ->assertSessionHasErrors('category');

    expect(CtfCategory::keys())->toBe([
        'web_security', 'log_analysis', 'forensics', 'network_security',
        'code_analysis', 'basic_cryptography', 'osint', 'security_investigation',
    ])->and(CtfCategory::canonicalKey('web'))->toBe('web_security')
        ->and(CtfCategory::canonicalKey('phishing'))->toBe('security_investigation')
        ->and(CtfCategory::label('password'))->toBe('Security Investigation')
        ->and(CtfCategory::isCompatiblePersistedValue('general'))->toBeTrue()
        ->and(CtfCategory::isCompatiblePersistedValue('arbitrary_category'))->toBeFalse();

    $this->actingAs($admin)
        ->get(route('platform.ctf.create'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Ctf/Editor')
            ->has('categories', 8)
            ->where('categories.0.key', 'web_security')
            ->where('categories.0.label', 'Web Security'));
});

test('existing draft stays grandfathered while new challenge draft requires review', function () {
    $admin = committedCtfUser('super_admin');
    $owner = DB::connection('pgsql_owner');
    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        'title' => 'Grandfathered Draft', 'description' => null, 'category' => 'general', 'difficulty' => 'beginner',
        'hint' => 'Legacy draft hint', 'is_active' => true, 'status' => 'draft', 'lifecycle_state' => 'active',
        'awareness_score_weight' => 100, 'awareness_score_enabled' => true, 'created_by' => $admin->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $draftId = $owner->table('ctf_challenge_versions')->insertGetId([
        'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'draft', 'title' => 'Grandfathered Draft',
        'description' => null, 'category' => 'general', 'difficulty' => 'beginner', 'points' => 100,
        'hint' => 'Legacy draft hint', 'review_required' => false, 'provenance' => 'authored', 'created_by' => $admin->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    app(CtfAuthoringService::class)->updateDraft($admin, $challengeId, $draftId, ctfContent(['title' => 'Grandfathered Updated']));
    $newChallenge = app(CtfAuthoringService::class)->create($admin, ctfContent(['title' => 'Flagship Draft']));
    $newVersion = $owner->table('ctf_challenge_versions')->where('challenge_id', $newChallenge->id)->first();

    expect($owner->table('ctf_challenge_versions')->where('id', $draftId)->value('review_required'))->toBeFalse()
        ->and($owner->table('ctf_challenge_versions')->where('id', $draftId)->value('hint'))->toBe('Legacy draft hint')
        ->and($newVersion->review_required)->toBeTrue();
});

test('draft hint authoring normalizes sanitizes reorders removes and validates invariants', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent([
        'flag' => 'FLAG{hint-authoring}',
        'hints' => [
            ['position' => 2, 'title' => 'Dua', 'body_html' => '<p onclick="bad()">Bandingkan <strong>domain</strong>.</p><img src=x>', 'unlock_after_incorrect_attempts' => 1],
            ['position' => 1, 'title' => 'Satu', 'body_html' => '<script>bad()</script><p>Periksa pengirim.</p>', 'unlock_after_incorrect_attempts' => 0],
            ['position' => 3, 'title' => null, 'body_html' => '<p>Laporkan artefak.</p>', 'unlock_after_incorrect_attempts' => 2],
        ],
    ]));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $hints = $owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $draft->id)->orderBy('position')->get();

    expect($hints)->toHaveCount(3)
        ->and($hints->pluck('title')->all())->toBe(['Satu', 'Dua', null])
        ->and($hints[0]->body_html)->toContain('<p>Periksa pengirim.</p>')->not->toContain('script')
        ->and($hints[1]->body_html)->toContain('<strong>domain</strong>')->not->toContain('onclick')->not->toContain('<img');

    $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent([
        'flag' => 'FLAG{hint-authoring}',
        'hints' => [
            ['position' => 1, 'title' => 'Dipindah', 'body_html' => '<p>Hint baru.</p>', 'unlock_after_incorrect_attempts' => 2],
        ],
    ]));
    expect($owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $draft->id)->count())->toBe(1)
        ->and($owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $draft->id)->value('title'))->toBe('Dipindah');

    foreach ([
        array_fill(0, 4, ['position' => 1, 'body_html' => '<p>x</p>', 'unlock_after_incorrect_attempts' => 0]),
        [['position' => 2, 'body_html' => '<p>x</p>', 'unlock_after_incorrect_attempts' => 0]],
        [['position' => 1, 'body_html' => '<p>x</p>', 'unlock_after_incorrect_attempts' => -1]],
        [
            ['position' => 1, 'body_html' => '<p>x</p>', 'unlock_after_incorrect_attempts' => 2],
            ['position' => 2, 'body_html' => '<p>y</p>', 'unlock_after_incorrect_attempts' => 1],
        ],
        [['position' => 1, 'body_html' => '<script>bad()</script>', 'unlock_after_incorrect_attempts' => 0]],
    ] as $invalidHints) {
        expect(fn () => $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent([
            'flag' => 'FLAG{hint-authoring}',
            'hints' => $invalidHints,
        ])))
            ->toThrow(ValidationException::class);
    }

    $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent(['flag' => 'FLAG{hint-authoring}', 'hints' => []]));
    expect($owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $draft->id)->count())->toBe(0);
});

test('incomplete review saves on draft but required review blocks publication until complete', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent([
        'flag' => 'FLAG{review-ready}',
        'review' => [
            'solution_explanation_html' => '<p onclick="bad()">Solusi parsial.</p><iframe src="https://evil.test"></iframe>',
            'security_concept_html' => null,
            'common_mistakes_html' => null,
            'remediation_html' => null,
        ],
    ]));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $review = $owner->table('ctf_challenge_version_reviews')->where('challenge_version_id', $draft->id)->first();

    expect($review->solution_explanation_html)->toBe('<p>Solusi parsial.</p>')
        ->and($review->security_concept_html)->toBeNull()
        ->and(fn () => $authoring->publish($admin, $challenge->id, $draft->id, 'FLAG{review-ready}'))->toThrow(ValidationException::class);

    $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent(['flag' => 'FLAG{review-ready}']));
    $published = $authoring->publish($admin, $challenge->id, $draft->id, 'FLAG{review-ready}');
    expect($published->state)->toBe('published')
        ->and($owner->table('ctf_challenge_version_reviews')->where('challenge_version_id', $draft->id)->value('common_mistakes_html'))->toBeNull();
});

test('replacement draft clones learning definitions without learner evidence and keeps legacy columns untouched', function () {
    $admin = committedCtfUser('super_admin');
    $learner = committedCtfUser('user');
    $authoring = app(CtfAuthoringService::class);
    $owner = DB::connection('pgsql_owner');
    $challenge = $authoring->create($admin, ctfContent([
        'flag' => 'FLAG{clone-learning}',
        'hints' => [['position' => 1, 'title' => 'Sumber', 'body_html' => '<p>Hint sumber.</p>', 'unlock_after_incorrect_attempts' => 0]],
    ]));
    $source = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $authoring->publish($admin, $challenge->id, $source->id, 'FLAG{clone-learning}');
    $sourceHint = $owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $source->id)->first();
    $owner->table('ctf_attempts')->insert([
        'tenant_id' => $learner->tenant_id, 'user_id' => $learner->id, 'challenge_version_id' => $source->id,
        'outcome' => 'incorrect', 'submitted_at' => now(), 'grading_version' => 'test', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->table('ctf_hint_unlocks')->insert([
        'tenant_id' => $learner->tenant_id, 'user_id' => $learner->id, 'challenge_id' => $challenge->id,
        'challenge_version_id' => $source->id, 'hint_id' => $sourceHint->id, 'unlocked_at' => now(), 'created_at' => now(),
    ]);
    $owner->table('ctf_solves')->insert([
        'tenant_id' => $learner->tenant_id, 'user_id' => $learner->id, 'challenge_id' => $challenge->id,
        'challenge_version_id' => $source->id, 'awarded_points_snapshot' => 100, 'grading_version' => 'test',
        'provenance' => 'authoritative_runtime', 'solved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $draft = $authoring->createDraft($admin, $challenge->id);
    expect($draft->review_required)->toBeTrue()
        ->and($draft->hint)->toBeNull()
        ->and($owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $draft->id)->count())->toBe(1)
        ->and($owner->table('ctf_challenge_version_reviews')->where('challenge_version_id', $draft->id)->count())->toBe(1)
        ->and($owner->table('ctf_attempts')->where('challenge_version_id', $draft->id)->count())->toBe(0)
        ->and($owner->table('ctf_hint_unlocks')->where('challenge_version_id', $draft->id)->count())->toBe(0)
        ->and($owner->table('ctf_solves')->where('challenge_version_id', $draft->id)->count())->toBe(0)
        ->and($owner->table('ctf_challenges')->where('id', $challenge->id)->value('hint'))->toBeNull();
});

test('learning content audit is metadata only and same-request raw flag embedding rolls back', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $owner = DB::connection('pgsql_owner');
    $rawFlag = 'FLAG{never-in-learning-content}';

    expect(fn () => $authoring->create($admin, ctfContent([
        'title' => 'Rejected Secret Content',
        'flag' => $rawFlag,
        'hints' => [['position' => 1, 'title' => 'Rahasia', 'body_html' => "<p>{$rawFlag}</p>", 'unlock_after_incorrect_attempts' => 0]],
    ])))->toThrow(ValidationException::class);
    expect($owner->table('ctf_challenges')->where('title', 'Rejected Secret Content')->exists())->toBeFalse();

    $challenge = $authoring->create($admin, ctfContent([
        'flag' => 'FLAG{safe-learning-content}',
        'hints' => [['position' => 1, 'title' => 'Aman', 'body_html' => '<p>Konten audit marker.</p>', 'unlock_after_incorrect_attempts' => 0]],
    ]));
    $audit = $owner->table('audit_logs')->where('subject_id', (string) $challenge->id)
        ->where('action', 'ctf.version.learning_content.updated')->first();
    $properties = json_decode($audit->properties, true, 512, JSON_THROW_ON_ERROR);
    $versionId = (int) $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->value('id');
    $expectedProperties = [
        'challenge_id' => $challenge->id,
        'challenge_version_id' => $versionId,
        'hint_count' => 1,
        'review_configured' => true,
        'review_required' => true,
    ];
    ksort($properties);
    ksort($expectedProperties);

    expect($properties)->toBe($expectedProperties)
        ->and($audit->properties)->not->toContain('Konten audit marker')
        ->and($audit->properties)->not->toContain('FLAG{')
        ->and($audit->properties)->not->toContain('<p>');
});

test('raw flag cannot persist in any authored learner content on create or later draft edit', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $owner = DB::connection('pgsql_owner');
    $rawFlag = 'FLAG{content-boundary-marker}';

    foreach (['title', 'description'] as $field) {
        expect(fn () => $authoring->create($admin, ctfContent([
            'title' => "Rejected {$field}",
            $field => "Konteks {$rawFlag} tidak boleh tersimpan.",
            'flag' => $rawFlag,
        ])))->toThrow(ValidationException::class, 'Konten pembelajaran tidak boleh memuat flag rahasia.');
    }

    $challenge = $authoring->create($admin, ctfContent(['flag' => $rawFlag]));
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $before = (array) $owner->table('ctf_challenge_versions')->where('id', $draft->id)->first();

    foreach (['title', 'description'] as $field) {
        expect(fn () => $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent([
            $field => "Edit {$rawFlag} ditolak.",
            'flag' => $rawFlag,
        ])))->toThrow(ValidationException::class, 'Konten pembelajaran tidak boleh memuat flag rahasia.');
    }

    expect(fn () => $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent([
        'hints' => [['position' => 1, 'title' => 'Petunjuk', 'body_html' => "<p>{$rawFlag}</p>", 'unlock_after_incorrect_attempts' => 0]],
        'flag' => $rawFlag,
    ])))->toThrow(ValidationException::class, 'Konten pembelajaran tidak boleh memuat flag rahasia.');
    expect(fn () => $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent([
        'review' => [
            'solution_explanation_html' => "<p>{$rawFlag}</p>",
            'security_concept_html' => '<p>Konsep aman.</p>',
            'common_mistakes_html' => null,
            'remediation_html' => '<p>Remediasi aman.</p>',
        ],
        'flag' => $rawFlag,
    ])))->toThrow(ValidationException::class, 'Konten pembelajaran tidak boleh memuat flag rahasia.');

    $after = (array) $owner->table('ctf_challenge_versions')->where('id', $draft->id)->first();
    $persistedContent = [
        $owner->table('ctf_challenges')->where('id', $challenge->id)->first(['title', 'description']),
        $owner->table('ctf_challenge_versions')->where('id', $draft->id)->first(['title', 'description']),
        $owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $draft->id)->get(['title', 'body_html'])->all(),
        $owner->table('ctf_challenge_version_reviews')->where('challenge_version_id', $draft->id)->get([
            'solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html',
        ])->all(),
    ];
    expect($after['title'])->toBe($before['title'])
        ->and($after['description'])->toBe($before['description'])
        ->and($owner->table('ctf_challenge_version_hints')->where('challenge_version_id', $draft->id)->count())->toBe(0)
        ->and(json_encode($persistedContent, JSON_THROW_ON_ERROR))->not->toContain($rawFlag)
        ->and($owner->table('audit_logs')->where('subject_id', (string) $challenge->id)->pluck('properties')->implode(' '))->not->toContain($rawFlag);
});

test('configured draft rejects content edits without raw flag confirmation', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{edit-confirmation}']));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();

    expect(fn () => $authoring->updateDraft($admin, $challenge->id, $draft->id, ctfContent([
        'title' => 'Edit tanpa konfirmasi',
    ])))->toThrow(ValidationException::class, 'Masukkan flag untuk memvalidasi');
    expect($owner->table('ctf_challenge_versions')->where('id', $draft->id)->value('title'))->toBe('Jejak Phishing');
});

test('raw flag is never flashed or returned and invalid input does not leak it', function () {
    $admin = committedCtfUser('super_admin');
    $marker = 'FLAG{CTF-1D-SECRET-LEAK-MARKER}';
    Log::spy();
    $response = $this->from(route('platform.ctf.create'))->actingAs($admin)->post(route('platform.ctf.store'), ctfContent([
        'title' => '',
        'flag' => $marker,
    ]));

    $response->assertRedirect(route('platform.ctf.create'))->assertSessionHasErrors('title');
    expect(session()->getOldInput('flag'))->toBeNull()
        ->and(json_encode(session()->all(), JSON_THROW_ON_ERROR))->not->toContain($marker);
    Log::shouldNotHaveReceived('error');
});

test('draft editing replaces verifier without exposing verifier material', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{old}']));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $before = $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $draft->id)->value('verifier');

    $this->actingAs($admin)->patch(route('platform.ctf.versions.update', [$challenge->id, $draft->id]), ctfContent([
        'title' => 'Jejak Phishing Diperbarui',
        'points' => 175,
        'flag' => 'FLAG{new}',
    ]))->assertRedirect();

    $after = $owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $draft->id)->value('verifier');
    $auditProperties = (string) $owner->table('audit_logs')
        ->where('subject_id', (string) $challenge->id)
        ->where('action', 'ctf.draft.updated')
        ->latest('id')
        ->value('properties');
    $audit = json_decode($auditProperties, true, 512, JSON_THROW_ON_ERROR);
    expect($after)->not->toBe($before);
    expect($audit)->toMatchArray([
        'version_id' => $draft->id,
        'version_number' => 1,
        'points_changed' => true,
        'flag_configuration_changed' => true,
    ])->and($auditProperties)->not->toContain('FLAG{', 'verifier', '175');
    $this->actingAs($admin)->get(route('platform.ctf.edit', $challenge->id))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Ctf/Editor')
            ->where('challenge.draft.flag_configured', true)
            ->missing('challenge.draft.verifier')
            ->missing('challenge.draft.verification_key_version'));
});

test('publishing enforces readiness and atomically replaces current version', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent());
    $owner = DB::connection('pgsql_owner');
    $v1 = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();

    expect(fn () => $authoring->publish($admin, $challenge->id, $v1->id, 'FLAG{v1}'))->toThrow(ValidationException::class);
    $authoring->updateDraft($admin, $challenge->id, $v1->id, ctfContent(['flag' => 'FLAG{v1}']));
    $authoring->publish($admin, $challenge->id, $v1->id, 'FLAG{v1}');
    $v2 = $authoring->createDraft($admin, $challenge->id);
    $authoring->updateDraft($admin, $challenge->id, $v2->id, ctfContent(['title' => 'Versi Dua', 'points' => 225, 'flag' => 'FLAG{v1}']));

    expect(fn () => $authoring->publish($admin, $challenge->id, $v2->id, 'FLAG{v1}', fn () => throw new RuntimeException('injected')))
        ->toThrow(RuntimeException::class, 'injected');
    expect($owner->table('ctf_challenge_versions')->where('id', $v1->id)->value('state'))->toBe('published')
        ->and($owner->table('ctf_challenge_versions')->where('id', $v2->id)->value('state'))->toBe('draft')
        ->and((int) $owner->table('ctf_challenges')->where('id', $challenge->id)->value('current_published_version_id'))->toBe($v1->id);

    $authoring->publish($admin, $challenge->id, $v2->id, 'FLAG{v1}');
    expect($owner->table('ctf_challenge_versions')->where('id', $v1->id)->value('state'))->toBe('retired')
        ->and($owner->table('ctf_challenge_versions')->where('id', $v2->id)->value('state'))->toBe('published')
        ->and((int) $owner->table('ctf_challenges')->where('id', $challenge->id)->value('current_published_version_id'))->toBe($v2->id);
});

test('publication rejects a pre-existing draft whose learning content contains the confirmed flag', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $rawFlag = 'FLAG{publish-content-guard}';
    $challenge = $authoring->create($admin, ctfContent(['flag' => $rawFlag]));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();

    $owner->table('ctf_challenge_versions')->where('id', $draft->id)->update([
        'description' => "Artefak lama tanpa sengaja memuat {$rawFlag}.",
    ]);

    expect(fn () => $authoring->publish($admin, $challenge->id, $draft->id, $rawFlag))
        ->toThrow(ValidationException::class, 'Konten pembelajaran tidak boleh memuat flag rahasia.');
    expect($owner->table('ctf_challenge_versions')->where('id', $draft->id)->value('state'))->toBe('draft')
        ->and($owner->table('ctf_challenges')->where('id', $challenge->id)->value('current_published_version_id'))->toBeNull()
        ->and($owner->table('audit_logs')->where('properties', 'like', "%{$rawFlag}%")->exists())->toBeFalse();
});

test('one open draft and published definitions are database enforced', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{one}']));
    $owner = DB::connection('pgsql_owner');
    $v1 = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $authoring->publish($admin, $challenge->id, $v1->id, 'FLAG{one}');
    $v2 = $authoring->createDraft($admin, $challenge->id);
    expect($authoring->createDraft($admin, $challenge->id)->id)->toBe($v2->id);

    expect(fn () => $owner->table('ctf_challenge_versions')->insert([
        ...array_diff_key(ctfContent(['title' => 'Competing Draft']), array_flip(['hints', 'review'])),
        'challenge_id' => $challenge->id,
        'version_number' => 3,
        'state' => 'draft',
        'provenance' => 'authored',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(fn () => DB::connection('pgsql_ctf_authoring')->table('ctf_challenge_versions')->where('id', $v1->id)->update(['title' => 'Mutated']))
        ->toThrow(QueryException::class);
});

test('archive retires discovery pointer and preserves verifier evidence', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{archive}']));
    $owner = DB::connection('pgsql_owner');
    $version = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $authoring->publish($admin, $challenge->id, $version->id, 'FLAG{archive}');
    $authoring->archive($admin, $challenge->id);
    $identity = $owner->table('ctf_challenges')->where('id', $challenge->id)->first();

    expect($identity->lifecycle_state)->toBe('archived')
        ->and($identity->current_published_version_id)->toBeNull()
        ->and($owner->table('ctf_challenge_versions')->where('id', $version->id)->value('state'))->toBe('retired')
        ->and($owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $version->id)->exists())->toBeTrue();
});

test('tenant admin learner and guest cannot access authoring routes', function () {
    foreach ([committedCtfUser('tenant_admin'), committedCtfUser('user')] as $actor) {
        $this->actingAs($actor)->get(route('platform.ctf.index'))->assertForbidden();
        $this->actingAs($actor)->post(route('platform.ctf.store'), ctfContent())->assertForbidden();
    }
    auth()->logout();
    $this->get(route('platform.ctf.index'))->assertRedirect(route('login'));
});

test('authoring role cannot read tenant attempts or results', function () {
    foreach (['ctf_attempts', 'ctf_solves'] as $table) {
        expect(fn () => DB::connection('pgsql_ctf_authoring')->table($table)->count())->toThrow(QueryException::class);
    }
});

test('missing HMAC key fails closed without bcrypt fallback', function () {
    $admin = committedCtfUser('super_admin');
    config()->set('ctf.verification.keys.1', null);

    expect(fn () => app(CtfAuthoringService::class)->create($admin, ctfContent(['flag' => 'FLAG{closed}'])))
        ->toThrow(ValidationException::class, 'Kunci verifikasi CTF belum dikonfigurasi dengan aman.');
    expect(DB::connection('pgsql_owner')->table('ctf_challenges')->where('title', 'Jejak Phishing')->exists())->toBeFalse();
});

test('legacy published clone requires canonical flag before publication', function () {
    $admin = committedCtfUser('super_admin');
    $owner = DB::connection('pgsql_owner');
    $identity = ctfContent();
    unset($identity['points'], $identity['flag'], $identity['hints'], $identity['review']);
    $challengeId = $owner->table('ctf_challenges')->insertGetId([
        ...$identity, 'is_active' => true,
        'status' => 'published', 'lifecycle_state' => 'active', 'awareness_score_weight' => 100,
        'awareness_score_enabled' => true, 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $versionId = $owner->table('ctf_challenge_versions')->insertGetId([
        ...array_diff_key(ctfContent(), array_flip(['hints', 'review'])), 'challenge_id' => $challengeId, 'version_number' => 1, 'state' => 'published',
        'provenance' => 'legacy_snapshot', 'created_by' => $admin->id, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $owner->statement("INSERT INTO ctf_challenge_version_verifiers (challenge_version_id, verifier_algorithm, normalization_version, verification_key_version, verifier, requires_rekey, created_at, updated_at) VALUES (?, 'legacy-bcrypt', 'legacy-trim-casefold-v1', NULL, convert_to(?, 'UTF8'), true, now(), now())", [$versionId, password_hash('flag{legacy}', PASSWORD_BCRYPT)]);
    $owner->table('ctf_challenges')->where('id', $challengeId)->update(['current_published_version_id' => $versionId]);

    $draft = app(CtfAuthoringService::class)->createDraft($admin, $challengeId);
    expect($owner->table('ctf_challenge_version_verifiers')->where('challenge_version_id', $draft->id)->exists())->toBeFalse()
        ->and(fn () => app(CtfAuthoringService::class)->publish($admin, $challengeId, $draft->id, 'FLAG{legacy}'))->toThrow(ValidationException::class);
});

test('separate workers serialize draft creation without duplicate number', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{race}']));
    $owner = DB::connection('pgsql_owner');
    $v1 = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $authoring->publish($admin, $challenge->id, $v1->id, 'FLAG{race}');

    $payload = json_encode(['operation' => 'draft', 'actor_id' => $admin->id, 'challenge_id' => $challenge->id], JSON_THROW_ON_ERROR);
    $environment = [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'awareness_testing', 'DB_OWNER_DATABASE' => 'awareness_testing',
        'CTF_FLAG_VERIFICATION_KEY_V1' => 'ctf-test-verification-key-v1-only-32-bytes',
    ];
    $processes = [
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
    ];
    foreach ($processes as $process) {
        $process->start();
    }
    foreach ($processes as $process) {
        $process->wait();
    }
    $outcomes = array_map(fn (Process $process) => json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR), $processes);

    expect(array_column($outcomes, 'status'))->toBe(['ok', 'ok'])
        ->and(array_unique(array_column($outcomes, 'version_id')))->toHaveCount(1)
        ->and($owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->where('state', 'draft')->count())->toBe(1)
        ->and($owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->where('version_number', 2)->count())->toBe(1);
});

test('separate workers serialize publication with one current published version', function () {
    $admin = committedCtfUser('super_admin');
    $authoring = app(CtfAuthoringService::class);
    $challenge = $authoring->create($admin, ctfContent(['flag' => 'FLAG{publish-race}']));
    $owner = DB::connection('pgsql_owner');
    $draft = $owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->first();
    $payload = json_encode(['operation' => 'publish', 'actor_id' => $admin->id, 'challenge_id' => $challenge->id, 'version_id' => $draft->id, 'flag' => 'FLAG{publish-race}'], JSON_THROW_ON_ERROR);
    $environment = [
        'APP_ENV' => 'testing', 'DB_DATABASE' => 'awareness_testing', 'DB_OWNER_DATABASE' => 'awareness_testing',
        'CTF_FLAG_VERIFICATION_KEY_V1' => 'ctf-test-verification-key-v1-only-32-bytes',
    ];
    $processes = [
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
        new Process([PHP_BINARY, base_path('tests/Support/ctf-authoring-worker.php'), $payload], base_path(), $environment),
    ];
    foreach ($processes as $process) {
        $process->start();
    }
    foreach ($processes as $process) {
        $process->wait();
    }
    $outcomes = array_map(fn (Process $process) => json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR), $processes);

    expect(collect($outcomes)->where('status', 'ok'))->toHaveCount(1)
        ->and(collect($outcomes)->where('status', 'controlled'))->toHaveCount(1)
        ->and($owner->table('ctf_challenge_versions')->where('challenge_id', $challenge->id)->where('state', 'published')->count())->toBe(1)
        ->and((int) $owner->table('ctf_challenges')->where('id', $challenge->id)->value('current_published_version_id'))->toBe($draft->id);
});
