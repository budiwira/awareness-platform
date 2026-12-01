<?php

use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\CtfChallenge;
use App\Models\CtfEvent;
use App\Models\CtfEventChallenge;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\QuizAttempt;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\TtxInject;
use App\Models\TtxSession;
use App\Models\User;
use App\Services\CourseLearningGainProjection;
use App\Services\CourseQuizRuntimeService;
use App\Services\CtfEventGradingService;
use App\Services\CtfEventService;
use App\Services\TenantEntitlement;
use App\Services\TtxSessionService;
use App\Support\Ctf\CtfEventGradingOutcome;
use App\Support\Database\FlagshipDemoSafety;
use App\Support\RichContentSanitizer;
use Database\Seeders\Data\PortfolioCourseContent;
use Database\Seeders\Data\PortfolioCtfContent;
use Database\Seeders\Data\PortfolioTtxContent;
use Database\Seeders\FlagshipDemoSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\FlagshipDemoTestCase;

uses(FlagshipDemoTestCase::class);

/**
 * @return array{password: string, ctf_flags: array{idor: string, spraying: string, bec: string}}
 */
function portfolioDemoTestSecrets(): array
{
    $secrets = [
        'password' => Str::random(48),
        'ctf_flags' => [
            'idor' => 'SECURAWARE{INV-1042}',
            'spraying' => 'SECURAWARE{naya_password_spraying}',
            'bec' => 'SECURAWARE{finance-nusantara-login.example}',
        ],
    ];
    config(['flagship_demo' => $secrets]);

    return $secrets;
}

/**
 * @return array<int, int>
 */
function portfolioDemoAnswers(QuizAttempt $attempt, bool $correct): array
{
    $questions = QuizQuestion::on('pgsql_owner')
        ->whereIn('id', $attempt->question_order ?? [])
        ->get()
        ->keyBy('id');
    $answers = [];

    foreach ($attempt->question_order ?? [] as $questionId) {
        $question = $questions->get($questionId);
        $optionOrder = $attempt->option_orders[$questionId] ?? [];
        if ($question === null || $optionOrder === []) {
            throw new LogicException('A demo quiz attempt is missing its authored question order.');
        }
        $correctIndex = array_search($question->correct_index, $optionOrder, true);
        if ($correctIndex === false) {
            throw new LogicException('A demo quiz attempt is missing its correct option.');
        }
        $answers[$questionId] = $correct
            ? $correctIndex
            : ($correctIndex === 0 ? 1 : 0);
    }

    return $answers;
}

test('flagship demo provisions the exact Portfolio v1.0 inventory with honest fresh states', function () {
    $secrets = portfolioDemoTestSecrets();
    DB::setDefaultConnection('pgsql_owner');
    $this->artisan('db:seed', ['--class' => FlagshipDemoSeeder::class, '--force' => true])->assertSuccessful();

    expect(Tenant::count())->toBe(3)
        ->and(User::count())->toBe(10)
        ->and(User::where('role', 'tenant_admin')->count())->toBe(3)
        ->and(User::where('role', 'user')->count())->toBe(6)
        ->and(User::whereNull('tenant_id')->where('role', 'super_admin')->count())->toBe(1)
        ->and(Course::count())->toBe(3)
        ->and(CourseVersion::where('state', 'published')->count())->toBe(3)
        ->and(TtxExercise::count())->toBe(3)
        ->and(TtxInject::count())->toBe(12)
        ->and(TtxSession::where('status', 'ready')->count())->toBe(3)
        ->and(CtfChallenge::on('pgsql_ctf_authoring')->count())->toBe(3)
        ->and(CtfEvent::count())->toBe(3);

    $entitlement = app(TenantEntitlement::class);
    Tenant::query()->orderBy('slug')->get()->each(function (Tenant $tenant) use ($entitlement): void {
        expect($tenant->users()->where('role', 'tenant_admin')->count())->toBe(1)
            ->and($tenant->users()->where('role', 'user')->count())->toBe(2)
            ->and($entitlement->hasFeature($tenant, 'training'))->toBeTrue()
            ->and($entitlement->hasFeature($tenant, 'ctf'))->toBeTrue()
            ->and($entitlement->hasFeature($tenant, 'ttx'))->toBeTrue()
            ->and(Subscription::where('tenant_id', $tenant->id)->where('status', 'active')->count())->toBe(1);
    });

    $enterprise = Package::query()->where('slug', 'enterprise')->sole();
    expect($enterprise->courses()->count())->toBe(3);

    $courseDefinitions = collect(PortfolioCourseContent::all())->keyBy('title');
    $publishedCourses = Course::query()->with('currentPublishedVersion')->orderBy('id')->get();
    foreach ($publishedCourses as $course) {
        $version = $course->currentPublishedVersion;
        if ($version === null) {
            throw new LogicException('A Portfolio Course is missing its published version.');
        }
        $definition = $courseDefinitions->get($version->title);
        if (! is_array($definition)) {
            throw new LogicException('A published Portfolio Course is missing its authored content fixture.');
        }
        expect($version->state)->toBe('published')
            ->and($version->modules()->count())->toBe(1);

        $module = $version->modules()->sole();
        $items = LearningItem::query()->where('course_module_id', $module->id)->orderBy('position')->get();
        $articles = $items->where('type', 'article');
        $placements = QuizPlacement::query()->whereIn('learning_item_id', $items->pluck('id'))->get()->keyBy('purpose');
        expect($articles)->toHaveCount(3)
            ->and($placements->keys()->sort()->values()->all())->toBe(['posttest', 'pretest']);

        $articleContents = ArticleContent::query()->whereIn('learning_item_id', $articles->pluck('id'))->get();
        expect($articleContents)->toHaveCount(3);
        foreach ($articleContents as $article) {
            $expectedArticle = collect($definition['articles'])->firstWhere(
                'title',
                $articles->firstWhere('id', $article->learning_item_id)?->title,
            );
            if (! is_array($expectedArticle)) {
                throw new LogicException('An authored Portfolio Course article is missing its fixture.');
            }
            $actualContent = str_replace(["\r\n", "\r"], "\n", $article->content_html);
            $expectedContent = str_replace(
                ["\r\n", "\r"],
                "\n",
                RichContentSanitizer::cleanCourseArticle($expectedArticle['content_html']),
            );
            expect(trim(strip_tags($actualContent)))->not->toBe('')
                ->and($actualContent)->toBe($expectedContent);
        }

        $pretest = $placements->get('pretest')->quiz;
        $posttest = $placements->get('posttest')->quiz;
        $pretestQuestions = $pretest->questions()->orderBy('position')->get();
        $posttestQuestions = $posttest->questions()->orderBy('position')->get();
        expect($pretestQuestions)->toHaveCount(6)
            ->and($posttestQuestions)->toHaveCount(6)
            ->and($pretestQuestions->pluck('question')->intersect($posttestQuestions->pluck('question')))->toBeEmpty();

        foreach ([
            'pretest' => $pretestQuestions,
            'posttest' => $posttestQuestions,
        ] as $purpose => $questions) {
            foreach ($questions->values() as $index => $question) {
                $expectedQuestion = $definition[$purpose][$index];
                expect($question->question)->toBe($expectedQuestion['question'])
                    ->and($question->options)->toBe($expectedQuestion['options'])
                    ->and($question->correct_index)->toBe($expectedQuestion['correct_index'])
                    ->and($question->explanation)->toBe($expectedQuestion['explanation']);
            }
        }
        foreach ($pretestQuestions->concat($posttestQuestions) as $question) {
            expect($question->options)->toHaveCount(4)
                ->and($question->correct_index >= 0)->toBeTrue()
                ->and($question->correct_index < count($question->options))->toBeTrue()
                ->and(trim((string) $question->explanation))->not->toBe('');
        }
    }

    $assignments = CourseAssignment::query()->with(['courseVersion', 'learner'])->get();
    expect($assignments)->toHaveCount(6);
    $assignedCourseTitles = $assignments->mapWithKeys(
        fn (CourseAssignment $assignment): array => [$assignment->learner->email => $assignment->courseVersion->title],
    )->sortKeys()->all();
    expect($assignedCourseTitles)->toBe([
        'andi.pratama@nusantara.demo.example' => 'Kenali Phishing & Business Email Compromise (BEC)',
        'ayu.wulandari@sentra.demo.example' => 'Ransomware: Pengenalan, Respons Awal & Pemulihan Aman',
        'bagas.mahendra@arunika.demo.example' => 'Perlindungan Data Pribadi & Social Engineering',
        'bima.aditya@sentra.demo.example' => 'Ransomware: Pengenalan, Respons Awal & Pemulihan Aman',
        'citra.lestari@arunika.demo.example' => 'Kenali Phishing & Business Email Compromise (BEC)',
        'rina.putri@nusantara.demo.example' => 'Perlindungan Data Pribadi & Social Engineering',
    ]);
    foreach ($assignments as $assignment) {
        expect($assignment->status->value)->toBe('assigned')
            ->and($assignment->started_at)->toBeNull()
            ->and($assignment->completed_at)->toBeNull()
            ->and($assignment->quizAttempts()->count())->toBe(0);
    }

    $owner = DB::connection('pgsql_owner');
    expect($owner->table('course_modules')->count())->toBe(3)
        ->and($owner->table('article_contents')->count())->toBe(9)
        ->and($owner->table('quiz_questions')->count())->toBe(36)
        ->and($owner->table('ctf_challenge_versions')->where('state', 'published')->count())->toBe(3)
        ->and($owner->table('ctf_challenge_version_hints')->count())->toBe(6)
        ->and($owner->table('ctf_challenge_version_verifiers')->count())->toBe(3)
        ->and($owner->table('ctf_challenge_version_reviews')->count())->toBe(3)
        ->and($owner->table('ctf_event_challenges')->count())->toBe(9)
        ->and($owner->table('ctf_event_participants')->count())->toBe(6)
        ->and($owner->table('ttx_session_participants')->count())->toBe(6)
        ->and($owner->table('ttx_session_responsibility_assignments')->count())->toBeGreaterThan(0)
        ->and($owner->table('quiz_attempts')->count())->toBe(0)
        ->and($owner->table('ctf_solves')->count())->toBe(0)
        ->and($owner->table('ctf_event_solves')->count())->toBe(0)
        ->and($owner->table('ttx_scores')->count())->toBe(0)
        ->and($owner->table('ttx_after_action_summaries')->count())->toBe(0)
        ->and($owner->table('phishing_campaigns')->count())->toBe(0);

    $challengeTitles = [
        'CTF-01 — IDOR: Akses Invoice di Luar Kepemilikan',
        'CTF-02 — SOC Log Analysis: Password Spraying Tersembunyi',
        'CTF-03 — Investigasi Email BEC: Tujuan Tautan Palsu',
    ];
    $publicContent = collect()
        ->concat($owner->table('ctf_challenges')->pluck('title'))
        ->concat($owner->table('ctf_challenges')->pluck('description'))
        ->concat($owner->table('ctf_challenge_versions')->pluck('title'))
        ->concat($owner->table('ctf_challenge_versions')->pluck('description'))
        ->concat($owner->table('ctf_challenge_version_hints')->pluck('title'))
        ->concat($owner->table('ctf_challenge_version_hints')->pluck('body_html'))
        ->concat($owner->table('ctf_challenge_version_reviews')->pluck('solution_explanation_html'))
        ->concat($owner->table('ctf_challenge_version_reviews')->pluck('security_concept_html'))
        ->concat($owner->table('ctf_challenge_version_reviews')->pluck('common_mistakes_html'))
        ->concat($owner->table('ctf_challenge_version_reviews')->pluck('remediation_html'));
    $persistedChallengeTitles = $owner->table('ctf_challenges')->orderBy('title')->pluck('title')->all();
    expect($persistedChallengeTitles)->toBe($challengeTitles);
    foreach (PortfolioCtfContent::all($secrets['ctf_flags']) as $definition) {
        $challenge = $owner->table('ctf_challenges')->where('title', $definition['title'])->firstOrFail();
        $version = $owner->table('ctf_challenge_versions')
            ->where('challenge_id', $challenge->id)
            ->where('state', 'published')
            ->firstOrFail();
        expect($version->title)->toBe($definition['title'])
            ->and($version->description)->toBe($definition['description'])
            ->and($version->category)->toBe($definition['category'])
            ->and($version->difficulty)->toBe($definition['difficulty'])
            ->and((int) $version->points)->toBe($definition['points']);

        $storedHints = $owner->table('ctf_challenge_version_hints')
            ->where('challenge_version_id', $version->id)
            ->orderBy('position')
            ->get();
        expect($storedHints)->toHaveCount(2);
        foreach ($storedHints as $index => $hint) {
            $expectedHint = $definition['hints'][$index];
            expect((int) $hint->position)->toBe($expectedHint['position'])
                ->and($hint->title)->toBe($expectedHint['title'])
                ->and($hint->body_html)->toBe(RichContentSanitizer::cleanCtfRichContent($expectedHint['body_html']))
                ->and((int) $hint->unlock_after_incorrect_attempts)->toBe($expectedHint['unlock_after_incorrect_attempts']);
        }

        $storedReview = $owner->table('ctf_challenge_version_reviews')
            ->where('challenge_version_id', $version->id)
            ->firstOrFail();
        foreach ($definition['review'] as $field => $content) {
            expect($storedReview->{$field})->toBe(RichContentSanitizer::cleanCtfRichContent($content));
        }
    }
    foreach ($owner->table('ctf_challenge_version_hints')->get() as $hint) {
        expect(trim(strip_tags($hint->title)))->not->toBe('')
            ->and(trim(strip_tags($hint->body_html)))->not->toBe('');
    }
    foreach ($owner->table('ctf_challenge_version_reviews')->get() as $review) {
        foreach (['solution_explanation_html', 'security_concept_html', 'common_mistakes_html', 'remediation_html'] as $field) {
            expect(trim(strip_tags($review->{$field})))->not->toBe('');
        }
    }
    foreach ($secrets['ctf_flags'] as $flag) {
        foreach ($publicContent as $content) {
            expect(is_string($content) && str_contains($content, $flag))->toBeFalse();
        }
    }

    $tenants = Tenant::query()->get()->keyBy('slug');
    $accountContracts = [
        FlagshipDemoSeeder::PLATFORM_ADMIN_EMAIL => ['Platform Admin', 'super_admin', null],
        'maya.santoso@nusantara.demo.example' => ['Maya Santoso', 'tenant_admin', 'pt-nusantara-digital'],
        'andi.pratama@nusantara.demo.example' => ['Andi Pratama', 'user', 'pt-nusantara-digital'],
        'rina.putri@nusantara.demo.example' => ['Rina Putri', 'user', 'pt-nusantara-digital'],
        'nadia.kusuma@arunika.demo.example' => ['Nadia Kusuma', 'tenant_admin', 'arunika-services'],
        'bagas.mahendra@arunika.demo.example' => ['Bagas Mahendra', 'user', 'arunika-services'],
        'citra.lestari@arunika.demo.example' => ['Citra Lestari', 'user', 'arunika-services'],
        'reza.kurniawan@sentra.demo.example' => ['Reza Kurniawan', 'tenant_admin', 'sentra-teknologi-indonesia'],
        'ayu.wulandari@sentra.demo.example' => ['Ayu Wulandari', 'user', 'sentra-teknologi-indonesia'],
        'bima.aditya@sentra.demo.example' => ['Bima Aditya', 'user', 'sentra-teknologi-indonesia'],
    ];
    $derivedPasswords = [];
    foreach ($accountContracts as $email => [$name, $role, $tenantSlug]) {
        $user = User::query()->where('email', $email)->sole();
        $password = FlagshipDemoSafety::passwordForEmail($email, $secrets['password']);
        $derivedPasswords[] = $password;
        $expectedTenantId = $tenantSlug === null ? null : $tenants->get($tenantSlug)->id;
        expect($user->name)->toBe($name)
            ->and($user->role->value)->toBe($role)
            ->and($user->tenant_id)->toBe($expectedTenantId)
            ->and(strlen($password) >= 64)->toBeTrue()
            ->and(Hash::check($password, $user->password))->toBeTrue();
    }
    expect(count($accountContracts))->toBe(10)
        ->and(count(array_unique($derivedPasswords)))->toBe(10);

    foreach ($tenants as $tenant) {
        $event = CtfEvent::query()->where('tenant_id', $tenant->id)->sole();
        expect($event->status->value)->toBe('active')
            ->and($event->challenges()->count())->toBe(3)
            ->and($event->participants()->count())->toBe(2)
            ->and($event->ends_at->isFuture())->toBeTrue();

        $exercise = TtxExercise::query()->where('tenant_id', $tenant->id)->sole();
        $session = TtxSession::query()->where('tenant_id', $tenant->id)->sole();
        $scenario = collect(PortfolioTtxContent::all())->firstWhere('tenant_slug', $tenant->slug);
        if (! is_array($scenario)) {
            throw new LogicException('A Portfolio TTX tenant is missing its authored scenario fixture.');
        }
        $injects = $exercise->injects()->orderBy('order')->get();
        expect($exercise->injects()->count())->toBe(4)
            ->and($exercise->title)->toBe($scenario['title'])
            ->and($exercise->scenario)->toBe($scenario['scenario'])
            ->and($exercise->objectives)->toBe($scenario['objectives'])
            ->and($exercise->scope)->toBe($scenario['scope'])
            ->and($injects->pluck('order')->all())->toBe([1, 2, 3, 4])
            ->and($exercise->sessions()->whereKey($session->id)->exists())->toBeTrue()
            ->and($session->status->value)->toBe('ready')
            ->and($session->started_at)->toBeNull()
            ->and($session->completed_at)->toBeNull()
            ->and($session->created_by)->toBe($tenant->users()->where('role', 'tenant_admin')->value('id'))
            ->and($session->participants()->count())->toBe(2)
            ->and($session->teams()->count())->toBe(1)
            ->and($session->responsibilityAssignments()->count())->toBeGreaterThan(0)
            ->and($session->injects()->count())->toBe(4)
            ->and($session->injects()->where('status', '!=', 'pending')->count())->toBe(0)
            ->and(is_array($session->exercise_snapshot))->toBeTrue()
            ->and(is_array($session->playbook_snapshot))->toBeTrue();
        foreach ($injects as $index => $inject) {
            $expectedInject = $scenario['injects'][$index];
            $expectedDescription = str_replace(["\r\n", "\r"], "\n", $expectedInject['description']);
            $actualDescription = str_replace(["\r\n", "\r"], "\n", $inject->description);
            expect($inject->title)->toBe($expectedInject['title'])
                ->and($actualDescription)->toBe($expectedDescription)
                ->and(array_diff($expectedInject['capability_codes'], $inject->capability_codes ?? []))->toBeEmpty()
                ->and($actualDescription)->toContain('Situasi:')
                ->toContain('Fakta yang diketahui:')
                ->toContain('Pertanyaan diskusi:');
        }
    }

    $primary = $tenants->get(FlagshipDemoSeeder::PRIMARY_TENANT_SLUG);
    $foreign = $tenants->get('arunika-services');
    $maya = User::query()->where('email', FlagshipDemoSeeder::PRIMARY_ADMIN_EMAIL)->sole();
    $andi = User::query()->where('email', FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL)->sole();
    $rina = User::query()->where('email', 'rina.putri@nusantara.demo.example')->sole();
    $bagas = User::query()->where('email', 'bagas.mahendra@arunika.demo.example')->sole();
    $foreignAdmin = User::query()->where('email', 'nadia.kusuma@arunika.demo.example')->sole();
    $primarySession = TtxSession::query()->where('tenant_id', $primary->id)->sole();
    $participantView = app(TtxSessionService::class)->readModel($andi, $primarySession);
    $facilitatorView = app(TtxSessionService::class)->readModel($maya, $primarySession);
    $primaryScenario = collect(PortfolioTtxContent::all())
        ->firstWhere('tenant_slug', FlagshipDemoSeeder::PRIMARY_TENANT_SLUG);
    if (! is_array($primaryScenario)) {
        throw new LogicException('The primary Portfolio TTX facilitator content is missing its authored fixture.');
    }
    $expectedPlaybookContent = PortfolioTtxContent::facilitatorPlaybookContent($primaryScenario);
    $actualPlaybookContent = str_replace(["\r\n", "\r"], "\n", $facilitatorView['playbook']['content']);
    $expectedPlaybookContent = str_replace(["\r\n", "\r"], "\n", $expectedPlaybookContent);
    expect($participantView['injects'])->toBeEmpty()
        ->and(array_key_exists('content', $participantView['playbook']))->toBeFalse()
        ->and($facilitatorView['injects'])->toHaveCount(4)
        ->and($actualPlaybookContent)->toBe($expectedPlaybookContent);

    expect(fn () => app(TtxSessionService::class)->readModel($bagas, $primarySession))
        ->toThrow(HttpException::class);
    $primaryEvent = CtfEvent::query()->where('tenant_id', $primary->id)->sole();
    expect(fn () => app(CtfEventService::class)->addParticipant($foreignAdmin, $primaryEvent, $bagas))
        ->toThrow(HttpException::class)
        ->and(fn () => app(CtfEventService::class)->addParticipant($rina, $primaryEvent, $bagas))
        ->toThrow(HttpException::class);

    $connection = config('database.connections.pgsql');
    $pdo = new PDO(sprintf(
        'pgsql:host=%s;port=%s;dbname=%s',
        $connection['host'],
        $connection['port'],
        $connection['database'],
    ), env('DB_APP_USERNAME'), env('DB_APP_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $context = $pdo->prepare("SELECT set_config('app.tenant_id', ?, false), set_config('app.user_id', ?, false), set_config('app.role', 'user', false)");
    $context->execute([$primary->id, (string) $andi->id]);
    foreach (['course_assignments', 'ctf_events', 'ttx_exercises', 'ttx_sessions'] as $table) {
        $statement = $pdo->prepare("SELECT count(*) FROM {$table} WHERE tenant_id = ?");
        $statement->execute([$foreign->id]);
        expect((int) $statement->fetchColumn())->toBe(0);
    }

    $platform = User::query()->where('email', FlagshipDemoSeeder::PLATFORM_ADMIN_EMAIL)->sole();
    DB::setDefaultConnection('pgsql');

    $this->post('/login', [
        'email' => $platform->email,
        'password' => FlagshipDemoSafety::passwordForEmail($platform->email, $secrets['password']),
    ])->assertRedirect();
    $this->assertAuthenticatedAs($platform);
    $this->get('/dashboard')->assertRedirect(route('platform.dashboard'));
    $this->get(route('platform.dashboard'))->assertOk();
    $this->get(route('tenant.dashboard'))->assertForbidden();
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();

    $this->post('/login', [
        'email' => $maya->email,
        'password' => FlagshipDemoSafety::passwordForEmail($maya->email, $secrets['password']),
    ])->assertRedirect();
    $this->assertAuthenticatedAs($maya);
    $this->get('/dashboard')->assertRedirect(route('tenant.dashboard'));
    $this->get(route('tenant.dashboard'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->where('stats.total_users', 3)
        ->where('courseStats.total', 2)
        ->where('courseStats.assigned', 2)
        ->where('courseStats.completed', 0)
        ->where('courseStats.completion_rate', 0));
    $this->get(route('platform.dashboard'))->assertForbidden();
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();

    $this->post('/login', [
        'email' => $andi->email,
        'password' => FlagshipDemoSafety::passwordForEmail($andi->email, $secrets['password']),
    ])->assertRedirect();
    $this->assertAuthenticatedAs($andi);
    $this->get('/dashboard')->assertRedirect(route('user.dashboard'));
    $this->get(route('user.dashboard'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('User/Dashboard')
        ->where('dashboard.tenant_name', 'PT Nusantara Digital')
        ->where('dashboard.primary_action.kind', 'ctf_event')
        ->where('dashboard.primary_action.state', 'actionable')
        ->where('dashboard.primary_action.status_label', 'Event aktif')
        ->where('dashboard.primary_action.progress.completed', 0)
        ->where('dashboard.primary_action.progress.total', 3)
        ->where('dashboard.security_activities.ctf.state', 'NEEDS_ACTION')
        ->where('dashboard.security_activities.tabletop.state', 'AVAILABLE')
        ->where('error', null));
    $this->get(route('tenant.dashboard'))->assertForbidden();
    $this->get(route('platform.dashboard'))->assertForbidden();
    $this->post(route('logout'))->assertRedirect();
    $this->assertGuest();

    DB::setDefaultConnection('pgsql_owner');
    $assignment = CourseAssignment::query()->where('tenant_id', $primary->id)->where('learner_id', $andi->id)->sole();
    $version = CourseVersion::query()->findOrFail($assignment->course_version_id);
    $module = CourseModule::query()->where('course_version_id', $version->id)->sole();
    $pretestItem = LearningItem::query()->where('course_module_id', $module->id)
        ->whereHas('quizPlacement', fn ($query) => $query->where('purpose', 'pretest'))
        ->sole();
    $posttestItem = LearningItem::query()->where('course_module_id', $module->id)
        ->whereHas('quizPlacement', fn ($query) => $query->where('purpose', 'posttest'))
        ->sole();
    $articles = LearningItem::query()->where('course_module_id', $module->id)->where('type', 'article')->orderBy('position')->get();

    DB::setDefaultConnection('pgsql');
    $pretestPayload = $this->actingAs($andi)->postJson(
        route('user.courses.items.quiz.start', [$assignment, $pretestItem]),
    )->assertOk()->json();
    expect($pretestPayload['questions'])->not->toBeEmpty();
    foreach ($pretestPayload['questions'] as $question) {
        expect(array_key_exists('correct_index', $question))->toBeFalse();
    }
    $pretestAttempt = QuizAttempt::on('pgsql_owner')->findOrFail($pretestPayload['attempt_id']);
    $this->actingAs($andi)->postJson(
        route('user.courses.items.quiz.submit', [$assignment, $pretestItem, $pretestAttempt]),
        ['answers' => portfolioDemoAnswers($pretestAttempt, false)],
    )->assertOk()->assertJsonPath('score', 0);

    foreach ($articles as $article) {
        $this->actingAs($andi)->get(route('user.courses.items.show', [$assignment, $article]))
            ->assertOk();
        $this->actingAs($andi)->post(route('user.courses.items.complete', [$assignment, $article]))
            ->assertRedirect();
    }

    $posttestPayload = $this->actingAs($andi)->postJson(
        route('user.courses.items.quiz.start', [$assignment, $posttestItem]),
    )->assertOk()->json();
    $posttestAttempt = QuizAttempt::on('pgsql_owner')->findOrFail($posttestPayload['attempt_id']);
    $this->actingAs($andi)->postJson(
        route('user.courses.items.quiz.submit', [$assignment, $posttestItem, $posttestAttempt]),
        ['answers' => portfolioDemoAnswers($posttestAttempt, true)],
    )->assertOk()->assertJsonPath('score', 100)->assertJsonPath('passed', true);

    DB::setDefaultConnection('pgsql_owner');
    $posttestReview = app(CourseQuizRuntimeService::class)->review(
        $andi,
        $assignment->fresh(),
        $posttestItem->id,
        $posttestAttempt->fresh(),
    );
    $learningGain = app(CourseLearningGainProjection::class)->forAssignment($assignment->fresh());
    expect($posttestReview['questions'][0]['explanation'])->not->toBe('')
        ->and($learningGain['baseline_pretest_score'])->toBe(0)
        ->and($learningGain['best_posttest_score'])->toBe(100)
        ->and($learningGain['learning_gain'])->toBe(100)
        ->and($assignment->fresh()->status->value)->toBe('completed');
    DB::setDefaultConnection('pgsql');
});

test('Portfolio CTF evidence answers grade through active tenant events', function () {
    $secrets = portfolioDemoTestSecrets();
    DB::setDefaultConnection('pgsql_owner');
    $this->artisan('db:seed', ['--class' => FlagshipDemoSeeder::class, '--force' => true])->assertSuccessful();

    $owner = DB::connection('pgsql_owner');
    expect($owner->table('ctf_event_attempts')->count())->toBe(0)
        ->and($owner->table('ctf_event_solves')->count())->toBe(0)
        ->and($owner->table('ctf_solves')->count())->toBe(0);

    $grader = app(CtfEventGradingService::class);
    /** @var list<array{tenant_slug: string, learner_email: string, challenge_title: string, flag_key: 'idor'|'spraying'|'bec'}> $cases */
    $cases = [
        [
            'tenant_slug' => 'pt-nusantara-digital',
            'learner_email' => FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL,
            'challenge_title' => 'CTF-01 — IDOR: Akses Invoice di Luar Kepemilikan',
            'flag_key' => 'idor',
        ],
        [
            'tenant_slug' => 'arunika-services',
            'learner_email' => 'bagas.mahendra@arunika.demo.example',
            'challenge_title' => 'CTF-02 — SOC Log Analysis: Password Spraying Tersembunyi',
            'flag_key' => 'spraying',
        ],
        [
            'tenant_slug' => 'sentra-teknologi-indonesia',
            'learner_email' => 'ayu.wulandari@sentra.demo.example',
            'challenge_title' => 'CTF-03 — Investigasi Email BEC: Tujuan Tautan Palsu',
            'flag_key' => 'bec',
        ],
    ];

    $primaryTenant = Tenant::query()->where('slug', 'pt-nusantara-digital')->sole();
    $primaryEvent = CtfEvent::query()->where('tenant_id', $primaryTenant->id)->sole();
    $idorChallengeId = (int) CtfChallenge::on('pgsql_owner')
        ->where('title', $cases[0]['challenge_title'])
        ->sole()->id;
    $primaryEventChallenge = CtfEventChallenge::on('pgsql_owner')
        ->where('event_id', $primaryEvent->id)
        ->where('challenge_id', $idorChallengeId)
        ->firstOrFail();
    $foreignTenant = Tenant::query()->where('slug', 'arunika-services')->sole();
    $foreignEvent = CtfEvent::query()->where('tenant_id', $foreignTenant->id)->sole();
    $foreignEventChallenge = CtfEventChallenge::on('pgsql_owner')
        ->where('event_id', $foreignEvent->id)
        ->where('challenge_id', $idorChallengeId)
        ->firstOrFail();
    $primaryLearner = User::query()->where('email', FlagshipDemoSeeder::PRIMARY_LEARNER_EMAIL)->sole();
    $primaryAdmin = User::query()->where('email', FlagshipDemoSeeder::PRIMARY_ADMIN_EMAIL)->sole();

    expect($grader->grade($primaryLearner, $foreignEventChallenge, $secrets['ctf_flags']['idor'])->status)
        ->toBe(CtfEventGradingOutcome::ACCESS_DENIED)
        ->and($grader->grade($primaryAdmin, $primaryEventChallenge, $secrets['ctf_flags']['idor'])->status)
        ->toBe(CtfEventGradingOutcome::ACCESS_DENIED)
        ->and($owner->table('ctf_event_attempts')->count())->toBe(0)
        ->and($owner->table('ctf_event_solves')->count())->toBe(0);

    $incorrectCandidate = 'SECURAWARE{not-the-evidence-answer}';
    foreach ($cases as $case) {
        $tenant = Tenant::query()->where('slug', $case['tenant_slug'])->sole();
        $event = CtfEvent::query()->where('tenant_id', $tenant->id)->sole();
        $challengeId = (int) CtfChallenge::on('pgsql_owner')
            ->where('title', $case['challenge_title'])
            ->sole()->id;
        $eventChallenge = CtfEventChallenge::on('pgsql_owner')
            ->where('event_id', $event->id)
            ->where('challenge_id', $challengeId)
            ->firstOrFail();
        $learner = User::query()->where('email', $case['learner_email'])->sole();
        $flag = $secrets['ctf_flags'][$case['flag_key']];

        $incorrect = $grader->grade($learner, $eventChallenge, $incorrectCandidate);
        expect($incorrect->status)->toBe(CtfEventGradingOutcome::INCORRECT)
            ->and($incorrect->attemptId)->not->toBeNull()
            ->and($incorrect->solveId)->toBeNull()
            ->and($owner->table('ctf_event_solves')->where('event_id', $event->id)->count())->toBe(0);

        $correct = $grader->grade($learner, $eventChallenge, $flag);
        expect($correct->status)->toBe(CtfEventGradingOutcome::SOLVED)
            ->and($correct->attemptId)->not->toBeNull()
            ->and($correct->solveId)->not->toBeNull()
            ->and($owner->table('ctf_event_solves')->where('event_id', $event->id)->count())->toBe(1)
            ->and($owner->table('ctf_event_attempts')->where('event_id', $event->id)->orderBy('id')->pluck('outcome')->all())
            ->toBe(['incorrect', 'correct']);
    }

    $attempts = $owner->table('ctf_event_attempts')->get()->toJson();
    expect($owner->table('ctf_event_attempts')->count())->toBe(6)
        ->and($owner->table('ctf_event_solves')->count())->toBe(3)
        ->and($owner->table('ctf_solves')->count())->toBe(0);
    foreach (array_values($secrets['ctf_flags']) as $flag) {
        expect($attempts)->not->toContain($flag);
    }
    expect($attempts)->not->toContain($incorrectCandidate);
});
