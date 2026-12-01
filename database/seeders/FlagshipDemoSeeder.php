<?php

namespace Database\Seeders;

use App\Domain\Tabletop\PlaybookPhaseStructure;
use App\Enums\CtfEventMode;
use App\Enums\UserRole;
use App\Models\AwarenessAudience;
use App\Models\AwarenessTopic;
use App\Models\Course;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\CtfChallenge;
use App\Models\Package;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AwarenessTaxonomyService;
use App\Services\CourseAssignmentService;
use App\Services\CourseAuthoringService;
use App\Services\CourseDraftService;
use App\Services\CourseGovernanceService;
use App\Services\CoursePublicationService;
use App\Services\CtfAuthoringService;
use App\Services\CtfEventService;
use App\Services\TtxSessionService;
use App\Support\Database\FlagshipDemoSafety;
use Database\Seeders\Data\PortfolioCourseContent;
use Database\Seeders\Data\PortfolioCtfContent;
use Database\Seeders\Data\PortfolioTtxContent;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class FlagshipDemoSeeder extends Seeder
{
    public const PLATFORM_ADMIN_EMAIL = 'platform-admin@securaware.demo.example';

    public const PRIMARY_TENANT_SLUG = 'pt-nusantara-digital';

    public const PRIMARY_ADMIN_EMAIL = 'maya.santoso@nusantara.demo.example';

    public const PRIMARY_LEARNER_EMAIL = 'andi.pratama@nusantara.demo.example';

    public function run(): void
    {
        if (! app()->environment(['testing', 'flagship-demo'])) {
            throw new LogicException('FlagshipDemoSeeder hanya boleh dijalankan pada environment testing atau flagship-demo.');
        }

        $secrets = FlagshipDemoSafety::runtimeSecrets();
        DB::setDefaultConnection('pgsql_owner');
        DB::statement("SELECT set_config('app.role', 'super_admin', false)");
        $this->call(PackageSeeder::class);

        $platform = $this->user(
            name: 'Platform Admin',
            email: self::PLATFORM_ADMIN_EMAIL,
            password: FlagshipDemoSafety::passwordForEmail(self::PLATFORM_ADMIN_EMAIL, $secrets['password']),
            role: UserRole::SuperAdmin,
        );
        $actors = $this->seedActors($secrets['password']);
        $enterprise = Package::query()->where('slug', 'enterprise')->sole();

        $courses = $this->seedCourses($platform, $enterprise);
        $this->assignCourses($actors, $courses);
        $this->seedCtf($platform, $actors, $secrets['ctf_flags']);
        $this->seedTtx($actors);
    }

    /**
     * @return array<string, array{tenant: Tenant, admin: User, learners: Collection<int, User>}>
     */
    private function seedActors(string $passwordSeed): array
    {
        $definitions = [
            [
                'name' => 'PT Nusantara Digital',
                'slug' => self::PRIMARY_TENANT_SLUG,
                'admin' => ['Maya Santoso', self::PRIMARY_ADMIN_EMAIL],
                'learners' => [
                    ['Andi Pratama', self::PRIMARY_LEARNER_EMAIL, 'Finance'],
                    ['Rina Putri', 'rina.putri@nusantara.demo.example', 'Human Resources'],
                ],
            ],
            [
                'name' => 'Arunika Services',
                'slug' => 'arunika-services',
                'admin' => ['Nadia Kusuma', 'nadia.kusuma@arunika.demo.example'],
                'learners' => [
                    ['Bagas Mahendra', 'bagas.mahendra@arunika.demo.example', 'Customer Success'],
                    ['Citra Lestari', 'citra.lestari@arunika.demo.example', 'People Operations'],
                ],
            ],
            [
                'name' => 'Sentra Teknologi Indonesia',
                'slug' => 'sentra-teknologi-indonesia',
                'admin' => ['Reza Kurniawan', 'reza.kurniawan@sentra.demo.example'],
                'learners' => [
                    ['Ayu Wulandari', 'ayu.wulandari@sentra.demo.example', 'Engineering'],
                    ['Bima Aditya', 'bima.aditya@sentra.demo.example', 'Security Operations'],
                ],
            ],
        ];

        $enterprise = Package::query()->where('slug', 'enterprise')->sole();
        $actors = [];
        foreach ($definitions as $definition) {
            $tenant = Tenant::query()->create([
                'name' => $definition['name'],
                'slug' => $definition['slug'],
                'status' => 'active',
            ]);
            $tenant->forceFill(['onboarding_completed_at' => now()])->save();
            Subscription::query()->create([
                'tenant_id' => $tenant->id,
                'package_id' => $enterprise->id,
                'kind' => 'standard',
                'status' => 'active',
                'started_at' => now()->subDay(),
            ]);

            [$adminName, $adminEmail] = $definition['admin'];
            $admin = $this->user(
                $adminName,
                $adminEmail,
                FlagshipDemoSafety::passwordForEmail($adminEmail, $passwordSeed),
                UserRole::TenantAdmin,
                $tenant,
            );
            $learners = collect($definition['learners'])->map(
                fn (array $learner): User => $this->user(
                    $learner[0],
                    $learner[1],
                    FlagshipDemoSafety::passwordForEmail($learner[1], $passwordSeed),
                    UserRole::User,
                    $tenant,
                ),
            );
            $actors[$tenant->slug] = compact('tenant', 'admin', 'learners');
        }

        return $actors;
    }

    private function user(
        string $name,
        string $email,
        string $password,
        UserRole $role,
        ?Tenant $tenant = null,
    ): User {
        $user = User::query()->create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
            'role' => $role,
            'tenant_id' => $tenant?->id,
            'is_active' => true,
            'show_on_leaderboard' => true,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /**
     * @return array<string, Course>
     */
    private function seedCourses(User $platform, Package $enterprise): array
    {
        $drafts = app(CourseDraftService::class);
        $authoring = app(CourseAuthoringService::class);
        $governance = app(CourseGovernanceService::class);
        $taxonomy = app(AwarenessTaxonomyService::class);
        $publication = app(CoursePublicationService::class);
        $courses = [];

        foreach (PortfolioCourseContent::all() as $definition) {
            $course = $drafts->createCourse(
                $platform,
                $definition['title'],
                $definition['description'],
                $definition['learning_objectives'],
                $definition['estimated_duration_minutes'],
            );
            $version = $course->currentDraftVersion;
            if (! $version instanceof CourseVersion) {
                throw new LogicException('A new demo Course did not receive its current draft version.');
            }

            $module = $authoring->createModule($platform, $course, [
                'title' => $definition['module_title'],
                'description' => $definition['module_description'],
            ]);
            $this->seedAssessment($authoring, $platform, $course, $module, 'pretest', $definition['pretest']);
            foreach ($definition['articles'] as $article) {
                $authoring->createLearningItem($platform, $course, $module->id, [
                    'type' => 'article',
                    'title' => $article['title'],
                    'is_required' => true,
                    'estimated_duration_seconds' => 360,
                    'content_html' => $article['content_html'],
                ]);
            }
            $this->seedAssessment($authoring, $platform, $course, $module, 'posttest', $definition['posttest']);

            $topic = $this->ensureTopic($taxonomy, $platform, $definition['topic']);
            $audience = $this->ensureAudience($taxonomy, $platform, $definition['audience']);
            $taxonomy->syncVersion($platform, $course, $version->id, [$topic->id], [$audience->id]);
            $governance->update($platform, $course, $version->id, [
                'content_owner_id' => $platform->id,
                'last_reviewed_on' => today()->toDateString(),
                'review_due_on' => today()->addYear()->toDateString(),
                'references' => [[
                    'label' => 'Portfolio v1.0 — Konten edukasi sintetis internal',
                ]],
            ]);
            $publication->publish($platform, $course, $version);
            $enterprise->courses()->attach($course->id, [
                'created_by' => $platform->id,
                'created_at' => now(),
            ]);
            $courses[$definition['key']] = $course->fresh();
        }

        return $courses;
    }

    /**
     * @param  list<array{question: string, options: list<string>, correct_index: int, explanation: string}>  $questions
     */
    private function seedAssessment(
        CourseAuthoringService $authoring,
        User $platform,
        Course $course,
        CourseModule $module,
        string $purpose,
        array $questions,
    ): void {
        $isPretest = $purpose === 'pretest';
        $title = $isPretest ? 'Pretest: Pemahaman Awal' : 'Posttest: Penerapan Materi';
        $item = $authoring->createLearningItem($platform, $course, $module->id, [
            'type' => 'quiz',
            'title' => $title,
            'is_required' => true,
            'estimated_duration_seconds' => 600,
            'purpose' => $purpose,
            'base_attempt_limit' => $isPretest ? 1 : 3,
            'passing_score' => $isPretest ? 100 : 75,
            'duration_minutes' => 12,
            'learner_instructions' => $isPretest
                ? 'Jawab berdasarkan pemahaman awal Anda. Hasil ini menjadi baseline, bukan penentu kelulusan.'
                : 'Terapkan materi pada skenario. Review penjelasan tersedia setelah attempt yang lulus.',
        ]);

        foreach ($questions as $question) {
            $authoring->createQuestion($platform, $course, $module->id, $item->id, $question);
        }
    }

    /**
     * @param  array{code: string, name: string}  $definition
     */
    private function ensureTopic(
        AwarenessTaxonomyService $taxonomy,
        User $platform,
        array $definition,
    ): AwarenessTopic {
        $topic = AwarenessTopic::query()->where('code', $definition['code'])->first();
        if ($topic === null) {
            return $taxonomy->createTopic($platform, $definition);
        }
        if (! $topic->is_active) {
            return $taxonomy->setTopicActive($platform, $topic, true);
        }

        return $topic;
    }

    /**
     * @param  array{code: string, name: string}  $definition
     */
    private function ensureAudience(
        AwarenessTaxonomyService $taxonomy,
        User $platform,
        array $definition,
    ): AwarenessAudience {
        $audience = AwarenessAudience::query()->where('code', $definition['code'])->first();
        if ($audience === null) {
            return $taxonomy->createAudience($platform, $definition);
        }
        if (! $audience->is_active) {
            return $taxonomy->setAudienceActive($platform, $audience, true);
        }

        return $audience;
    }

    /**
     * @param  array<string, array{tenant: Tenant, admin: User, learners: Collection<int, User>}>  $actors
     * @param  array<string, Course>  $courses
     */
    private function assignCourses(array $actors, array $courses): void
    {
        $assignments = [
            [self::PRIMARY_TENANT_SLUG, self::PRIMARY_LEARNER_EMAIL, 'C-01'],
            [self::PRIMARY_TENANT_SLUG, 'rina.putri@nusantara.demo.example', 'C-03'],
            ['arunika-services', 'bagas.mahendra@arunika.demo.example', 'C-03'],
            ['arunika-services', 'citra.lestari@arunika.demo.example', 'C-01'],
            ['sentra-teknologi-indonesia', 'ayu.wulandari@sentra.demo.example', 'C-02'],
            ['sentra-teknologi-indonesia', 'bima.aditya@sentra.demo.example', 'C-02'],
        ];
        $service = app(CourseAssignmentService::class);

        foreach ($assignments as [$tenantSlug, $learnerEmail, $courseKey]) {
            $actor = $actors[$tenantSlug];
            $learner = $actor['learners']->firstWhere('email', $learnerEmail);
            if (! $learner instanceof User || ! isset($courses[$courseKey])) {
                throw new LogicException('Portfolio Course assignment references an unknown demo actor or Course.');
            }
            $service->create($actor['admin'], $learner->id, $courses[$courseKey]->id);
        }
    }

    /**
     * @param  array<string, array{tenant: Tenant, admin: User, learners: Collection<int, User>}>  $actors
     * @param  array{idor: string, spraying: string, bec: string}  $flags
     */
    private function seedCtf(User $platform, array $actors, array $flags): void
    {
        $authoring = app(CtfAuthoringService::class);
        $challenges = [];
        foreach (PortfolioCtfContent::all($flags) as $definition) {
            $challenge = $authoring->create($platform, $definition);
            $versionId = (int) DB::connection('pgsql_ctf_authoring')->table('ctf_challenge_versions')
                ->where('challenge_id', $challenge->id)
                ->where('state', 'draft')
                ->value('id');
            if ($versionId < 1) {
                throw new LogicException('A curated CTF challenge did not receive its draft version.');
            }
            $authoring->publish($platform, $challenge->id, $versionId, $definition['flag']);
            $challenges[] = CtfChallenge::on('pgsql_ctf_authoring')->findOrFail($challenge->id);
        }

        $events = app(CtfEventService::class);
        foreach ($actors as $actor) {
            $event = $events->createDraft(
                $actor['admin'],
                CtfEventMode::Individual,
                'CTF Portfolio v1.0 — '.$actor['tenant']->name,
                'Latihan analisis keamanan berbasis artefak sintetis; tidak ada target atau layanan eksternal.',
                now()->subMinutes(5),
                now()->addDays(30),
            );
            foreach ($challenges as $challenge) {
                $events->addChallenge($actor['admin'], $event, $challenge);
            }
            foreach ($actor['learners'] as $learner) {
                $events->addParticipant($actor['admin'], $event, $learner);
            }
            $event = $events->schedule($actor['admin'], $event);
            $events->reconcileTimeState($actor['admin'], $event, now());
        }
    }

    /**
     * @param  array<string, array{tenant: Tenant, admin: User, learners: Collection<int, User>}>  $actors
     */
    private function seedTtx(array $actors): void
    {
        $content = new TtxContentSeeder;
        $service = app(TtxSessionService::class);

        foreach (PortfolioTtxContent::all() as $definition) {
            $actor = $actors[$definition['tenant_slug']] ?? null;
            if ($actor === null) {
                throw new LogicException('Portfolio TTX references an unknown demo tenant.');
            }
            $exercise = $content->provisionPortfolioScenario($actor['tenant'], $definition);
            $session = $service->create(
                $actor['admin'],
                $exercise,
                'Sesi Demo — '.$definition['title'],
            );
            $team = $service->createTeam(
                $actor['admin'],
                $session,
                'Tim Respons '.$actor['tenant']->name,
                'Diskusi lintas fungsi untuk dua learner; fasilitator tenant admin.',
            );
            $service->updateTeamResponsibilities(
                $actor['admin'],
                $session,
                $team->id,
                'Menilai fakta, mengoordinasikan keputusan, dan menetapkan tindak lanjut.',
            );
            foreach ($actor['learners'] as $learner) {
                $service->assignParticipant($actor['admin'], $session, $learner, $team);
            }
            foreach (PlaybookPhaseStructure::relevantKeys($session->playbook_snapshot, $session->exercise_snapshot) as $phaseKey) {
                $service->assignResponsibility($actor['admin'], $session, $team->id, $phaseKey, 'primary');
            }
            $service->markReady($actor['admin'], $session);
        }
    }
}
