<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\CaseParticipation;
use App\Models\CaseScene;
use App\Models\CaseStudy;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\LearningItem;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\QuizQuestion;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TrainingModule;
use App\Models\TtxExercise;
use App\Models\TtxScore;
use App\Models\TtxTeam;
use App\Models\TtxTeamMember;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing', 'flagship-demo'])) {
            throw new \LogicException('DemoSeeder hanya boleh dijalankan pada environment local atau testing.');
        }

        // Seeder bertindak sebagai platform agar lolos RLS
        DB::statement("SELECT set_config('app.role', 'super_admin', false)");

        // ---------- TENANTS ----------
        $acme = Tenant::updateOrCreate(['slug' => 'acme'], ['name' => 'Acme Corporation', 'status' => 'active']);
        $beta = Tenant::updateOrCreate(['slug' => 'beta'], ['name' => 'Beta Mandiri', 'status' => 'active']);

        // ---------- SUPER ADMIN ----------
        User::firstOrCreate(
            ['email' => 'superadmin@platform.local'],
            ['name' => 'Super Admin', 'password' => 'password', 'role' => UserRole::SuperAdmin, 'tenant_id' => null, 'is_active' => true]
        );

        // ---------- USERS ----------
        $mkUser = function (Tenant $t, string $name, string $email, UserRole $role) {
            return User::firstOrCreate(
                ['email' => $email],
                ['name' => $name, 'password' => 'password', 'tenant_id' => $t->id, 'role' => $role, 'is_active' => true]
            );
        };

        $acmeAdmin = $mkUser($acme, 'Admin Acme', 'admin@acme.local', UserRole::TenantAdmin);
        $betaAdmin = $mkUser($beta, 'Admin Beta', 'admin@beta.local', UserRole::TenantAdmin);

        $acmeUsers = collect([
            ['Budi Santoso', 'budi@acme.local'],
            ['Sari Wijaya', 'sari@acme.local'],
            ['Andi Pratama', 'andi@acme.local'],
            ['Dewi Lestari', 'dewi@acme.local'],
            ['Rizky Hakim', 'rizky@acme.local'],
            ['Maya Putri', 'maya@acme.local'],
        ])->map(fn ($u) => $mkUser($acme, $u[0], $u[1], UserRole::User));

        $betaUser = $mkUser($beta, 'User Beta', 'user@beta.local', UserRole::User);

        // ---------- MODULES + QUIZZES ----------
        $mkModule = function (string $title, string $desc) {
            $m = TrainingModule::firstOrCreate(['title' => $title], [
                'description' => $desc,
                'content' => "Materi {$title}: pahami konsep, kenali tanda bahaya, terapkan praktik terbaik.",
                'duration_minutes' => 15,
                'is_active' => true,
            ]);

            $quiz = Quiz::firstOrCreate(['training_module_id' => $m->id], [
                'title' => 'Quiz: '.$title,
                'passing_score' => 70,
                'is_active' => true,
            ]);

            if ($quiz->questions()->count() === 0) {
                QuizQuestion::create([
                    'quiz_id' => $quiz->id,
                    'question' => "Manakah tindakan paling tepat terkait {$title}?",
                    'options' => ['Verifikasi sebelum bertindak', 'Abaikan prosedur', 'Bagikan kredensial', 'Nonaktifkan keamanan'],
                    'correct_index' => 0,
                ]);
                QuizQuestion::create([
                    'quiz_id' => $quiz->id,
                    'question' => 'Saat menemukan kejanggalan, langkah pertama adalah...',
                    'options' => ['Melapor ke tim keamanan', 'Teruskan ke semua orang', 'Hapus bukti', 'Diam saja'],
                    'correct_index' => 0,
                ]);
            }

            return $m;
        };

        $modPhishing = $mkModule('Phishing Awareness', 'Mengenali email phishing.');
        $modPassword = $mkModule('Password Hygiene', 'Menjaga password tetap kuat.');
        $modSocial = $mkModule('Social Engineering', 'Menghadapi manipulasi sosial.');

        // ---------- CASE STUDY ----------
        $case = CaseStudy::firstOrCreate(['title' => 'Kasus: Email Mencurigakan'], [
            'description' => 'Anda menerima email yang meminta reset password mendesak.',
            'difficulty' => 'beginner',
            'duration_minutes' => 10,
            'is_active' => true,
        ]);

        if ($case->scenes()->count() === 0) {
            CaseScene::create([
                'case_study_id' => $case->id,
                'order' => 1,
                'situation' => 'Email masuk mengaku dari IT, meminta password untuk "verifikasi mendesak".',
                'options' => [
                    ['text' => 'Membalas dan memberikan password', 'quality' => 'poor', 'feedback' => 'Jangan pernah membagikan password.'],
                    ['text' => 'Meneruskan ke tim keamanan tanpa klik tautan', 'quality' => 'best', 'feedback' => 'Tepat! Eskalasi ke tim keamanan.'],
                    ['text' => 'Mengklik tautan untuk memastikan', 'quality' => 'poor', 'feedback' => 'Berisiko â€” tautan bisa berbahaya.'],
                ],
            ]);
            CaseScene::create([
                'case_study_id' => $case->id,
                'order' => 2,
                'situation' => 'Rekan mengaku butuh "bantuan mendesak" via chat dan meminta kode OTP.',
                'options' => [
                    ['text' => 'Memberikan OTP karena rekan sendiri', 'quality' => 'poor', 'feedback' => 'OTP jangan dibagikan ke siapa pun.'],
                    ['text' => 'Konfirmasi via kanal lain (telepon langsung)', 'quality' => 'best', 'feedback' => 'Benar â€” verifikasi via kanal terpisah.'],
                ],
            ]);
        }

        // ---------- SUBSCRIPTIONS ----------
        $pro = Package::where('slug', 'pro')->first();
        $enterprise = Package::where('slug', 'enterprise')->first();
        $starter = Package::where('slug', 'starter')->first();

        if ($enterprise) {
            $subscription = Subscription::where('tenant_id', $acme->id)->where('status', 'active')->latest('id')->first();
            if ($subscription) {
                $subscription->forceFill(['package_id' => $enterprise->id])->save();
            } else {
                Subscription::create(['tenant_id' => $acme->id, 'package_id' => $enterprise->id, 'status' => 'active', 'started_at' => now()->subMonths(2)]);
            }
        }
        if ($starter && ! Subscription::where('tenant_id', $beta->id)->where('status', 'active')->exists()) {
            Subscription::create(['tenant_id' => $beta->id, 'package_id' => $starter->id, 'status' => 'active', 'started_at' => now()->subMonth()]);
        }

        // Unit-test transactions are invisible to the dedicated authoring connection.
        // The CTF seeder has a committed multi-connection integration test of its own.
        if (! app()->runningUnitTests() || DB::transactionLevel() === 0) {
            $this->call(CtfDemoSeeder::class);
        }

        // ---------- CANONICAL COURSE ----------
        $platform = User::where('email', 'superadmin@platform.local')->firstOrFail();
        $course = Course::where('code', 'demo-phishing-awareness')->first()
            ?? Course::forceCreate(['code' => 'demo-phishing-awareness', 'created_by' => $platform->id, 'next_version_number' => 2]);
        $version = $course->currentPublishedVersion;
        if (! $version) {
            $version = DB::transaction(function () use ($course, $platform): CourseVersion {
                $version = CourseVersion::forceCreate([
                    'course_id' => $course->id,
                    'version_number' => 1,
                    'state' => 'draft',
                    'title' => 'Phishing Awareness',
                    'description' => 'Course demo untuk mengukur peningkatan awareness phishing.',
                    'learning_objectives' => ['Mengenali indikator phishing', 'Memilih tindakan pelaporan yang aman'],
                    'estimated_duration_minutes' => 20,
                    'created_by' => $platform->id,
                ]);
                $module = CourseModule::forceCreate([
                    'course_version_id' => $version->id,
                    'title' => 'Kenali dan Tanggapi Phishing',
                    'description' => 'Alur Pretest, materi inti, dan Posttest.',
                    'position' => 1,
                ]);
                $items = collect([
                    ['type' => 'quiz', 'title' => 'Pretest Awareness', 'position' => 1, 'duration' => 180],
                    ['type' => 'article', 'title' => 'Indikator dan Pelaporan Phishing', 'position' => 2, 'duration' => 600],
                    ['type' => 'quiz', 'title' => 'Posttest Awareness', 'position' => 3, 'duration' => 180],
                ])->map(fn (array $item) => LearningItem::forceCreate([
                    'course_module_id' => $module->id,
                    'type' => $item['type'],
                    'title' => $item['title'],
                    'position' => $item['position'],
                    'is_required' => true,
                    'estimated_duration_seconds' => $item['duration'],
                ]));
                ArticleContent::forceCreate([
                    'learning_item_id' => $items[1]->id,
                    'content_html' => '<h2>Verifikasi sebelum bertindak</h2><p>Periksa pengirim, tujuan tautan, dan konteks permintaan. Laporkan pesan mencurigakan melalui kanal resmi organisasi.</p>',
                ]);
                foreach ([0 => ['pretest', 1], 2 => ['posttest', 3]] as $index => [$purpose, $limit]) {
                    $quiz = Quiz::forceCreate([
                        'course_version_id' => $version->id,
                        'title' => ucfirst($purpose).' Phishing Awareness',
                        'passing_score' => 70,
                        'duration_minutes' => 5,
                        'is_active' => true,
                        'purpose' => null,
                    ]);
                    QuizQuestion::create([
                        'quiz_id' => $quiz->id,
                        'position' => 1,
                        'question' => 'Apa tindakan paling aman saat menerima permintaan kredensial mendesak?',
                        'options' => ['Verifikasi melalui kanal resmi', 'Kirim kredensial agar cepat', 'Klik semua tautan', 'Teruskan ke semua rekan'],
                        'correct_index' => 0,
                        'explanation' => 'Verifikasi independen mencegah manipulasi melalui urgensi palsu.',
                    ]);
                    QuizPlacement::forceCreate([
                        'learning_item_id' => $items[$index]->id,
                        'quiz_id' => $quiz->id,
                        'purpose' => $purpose,
                        'base_attempt_limit' => $limit,
                        'learner_instructions' => $purpose === 'pretest'
                            ? 'Jawab sesuai pemahaman awal Anda.'
                            : 'Gunakan materi Course untuk memilih tindakan paling aman.',
                    ]);
                }
                $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
                $course->forceFill(['current_published_version_id' => $version->id, 'current_draft_version_id' => null])->save();

                return $version;
            });
        }
        foreach (collect([$pro, $starter])->filter() as $package) {
            $package->courses()->syncWithoutDetaching([$course->id => ['created_by' => $platform->id, 'created_at' => now()]]);
        }

        // ---------- ACTIVITY PER USER ----------
        $profiles = [
            ['user' => $acmeUsers[0], 'quiz' => [90, 85, 100], 'case' => 100, 'ttx' => 90],
            ['user' => $acmeUsers[1], 'quiz' => [80, 75, 0], 'case' => 80, 'ttx' => 80],
            ['user' => $acmeUsers[2], 'quiz' => [50, 40, 0], 'case' => null, 'ttx' => null],
            ['user' => $acmeUsers[3], 'quiz' => [70, 80, 60], 'case' => 60, 'ttx' => 70],
            ['user' => $acmeUsers[4], 'quiz' => [null, null, null], 'case' => null, 'ttx' => null],
            ['user' => $acmeUsers[5], 'quiz' => [100, 90, 80], 'case' => 100, 'ttx' => 85],
        ];

        $scenes = CaseScene::query()->where('case_study_id', $case->id)->orderBy('order')->get();

        foreach ($profiles as $p) {
            $u = $p['user'];

            if (! CourseAssignment::where(['tenant_id' => $u->tenant_id, 'learner_id' => $u->id, 'course_id' => $course->id])->exists()) {
                CourseAssignment::forceCreate([
                    'tenant_id' => $u->tenant_id,
                    'learner_id' => $u->id,
                    'course_id' => $course->id,
                    'course_version_id' => $version->id,
                    'assigned_by' => $acmeAdmin->id,
                    'status' => 'assigned',
                    'assigned_at' => now()->subDays(7),
                ]);
            }

            if ($p['case'] !== null) {
                CaseParticipation::firstOrCreate(
                    ['user_id' => $u->id, 'case_study_id' => $case->id],
                    [
                        'tenant_id' => $u->tenant_id,
                        'status' => 'completed',
                        'score' => $p['case'],
                        'decisions' => $scenes->mapWithKeys(fn (CaseScene $s) => [$s->id => 1])->all(),
                        'completed_at' => now()->subDays(rand(1, 15)),
                    ]
                );
            }

        }

        // ---------- TTX + SCORES ----------
        $exercise = TtxExercise::firstOrCreate(
            ['tenant_id' => $acme->id, 'title' => 'TTX: Ransomware Rumah Sakit (Demo)'],
            [
                'scenario' => 'Serangan ransomware mengunci server EMR rumah sakit.',
                'objectives' => 'Uji koordinasi & eskalasi antar tim.',
                'scope' => 'Ransomware / Kesehatan',
                'phase' => 'completed',
                'scheduled_at' => now()->subDays(7),
                'aar_notes' => 'Koordinasi baik; eskalasi ke manajemen perlu dipercepat.',
                'corrective_actions' => ['Perbarui SOP eskalasi', 'Latihan komunikasi eksternal rutin'],
            ]
        );

        $teamDefs = ['Tim Incident Response', 'Tim Recovery', 'Tim Komunikasi', 'Tim Top Management'];
        $memberPool = $acmeUsers->merge(collect([$acmeAdmin]));

        foreach ($teamDefs as $ti => $name) {
            $team = TtxTeam::firstOrCreate(
                ['tenant_id' => $acme->id, 'exercise_id' => $exercise->id, 'name' => $name],
                ['description' => $name]
            );

            TtxTeamMember::firstOrCreate(
                ['team_id' => $team->id, 'user_id' => $memberPool[$ti % $memberPool->count()]->id],
                ['tenant_id' => $acme->id, 'role_in_team' => 'lead']
            );
        }

        foreach ($profiles as $p) {
            if ($p['ttx'] !== null) {
                TtxScore::firstOrCreate(
                    ['user_id' => $p['user']->id, 'exercise_id' => $exercise->id],
                    ['tenant_id' => $acme->id, 'score' => $p['ttx']]
                );
            }
        }

        // ---------- BETA: aktivitas minimal (kontras di platform report) ----------
        if (! CourseAssignment::where(['tenant_id' => $beta->id, 'learner_id' => $betaUser->id, 'course_id' => $course->id])->exists()) {
            CourseAssignment::forceCreate([
                'tenant_id' => $beta->id,
                'learner_id' => $betaUser->id,
                'course_id' => $course->id,
                'course_version_id' => $version->id,
                'assigned_by' => $betaAdmin->id,
                'status' => 'assigned',
                'assigned_at' => now()->subDay(),
            ]);
        }
    }
}
