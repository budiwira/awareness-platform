<?php

namespace Database\Seeders;

use App\Domain\Tabletop\PlaybookPhaseStructure;
use App\Enums\CtfEventMode;
use App\Enums\UserRole;
use App\Models\ArticleContent;
use App\Models\Course;
use App\Models\CourseAssignment;
use App\Models\CourseModule;
use App\Models\CourseVersion;
use App\Models\CtfChallenge;
use App\Models\LearningItem;
use App\Models\OrganizationalUnit;
use App\Models\Package;
use App\Models\Quiz;
use App\Models\QuizPlacement;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TtxExercise;
use App\Models\User;
use App\Services\CtfAuthoringService;
use App\Services\CtfEventService;
use App\Services\CtfGradingService;
use App\Services\TtxSessionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class FlagshipDemoSeeder extends Seeder
{
    public const PRIMARY_TENANT_SLUG = 'pt-nusantara-digital';

    public const PRIMARY_ADMIN_EMAIL = 'maya.santoso@nusantara.demo.example';

    public const PRIMARY_LEARNER_EMAIL = 'andi.pratama@nusantara.demo.example';

    public function run(): void
    {
        if (! app()->environment(['testing', 'flagship-demo'])) {
            throw new LogicException('FlagshipDemoSeeder hanya boleh dijalankan pada environment testing atau flagship-demo.');
        }

        DB::setDefaultConnection('pgsql_owner');
        DB::statement("SELECT set_config('app.role', 'super_admin', false)");
        $this->call(PackageSeeder::class);

        $platform = User::create([
            'name' => 'Super Admin', 'email' => 'superadmin@platform.local', 'password' => 'password',
            'role' => UserRole::SuperAdmin, 'tenant_id' => null, 'is_active' => true,
        ]);

        $definitions = [
            [
                'name' => 'PT Nusantara Digital', 'slug' => 'acme',
                'admin' => ['Maya Santoso', 'admin@acme.local'],
                'learners' => [
                    ['Andi Pratama', self::PRIMARY_LEARNER_EMAIL, 'Finance', true],
                    ['Rina Putri', 'rina.putri@nusantara.demo.example', 'Human Resources', true],
                    ['Dimas Saputra', 'dimas.saputra@nusantara.demo.example', 'IT Support', true],
                    ['Fajar Nugroho', 'fajar.nugroho@nusantara.demo.example', 'Operations', false],
                ],
            ],
            [
                'name' => 'Arunika Services', 'slug' => 'arunika-services',
                'admin' => ['Nadia Kusuma', 'nadia.kusuma@arunika.demo.example'],
                'learners' => [
                    ['Bagas Mahendra', 'bagas.mahendra@arunika.demo.example', 'Customer Success', true],
                    ['Citra Lestari', 'citra.lestari@arunika.demo.example', 'People Operations', true],
                    ['Eko Prabowo', 'eko.prabowo@arunika.demo.example', 'Service Delivery', true],
                    ['Laila Ramadhani', 'laila.ramadhani@arunika.demo.example', 'Finance', false],
                ],
            ],
            [
                'name' => 'Sentra Teknologi Indonesia', 'slug' => 'sentra-teknologi-indonesia',
                'admin' => ['Reza Kurniawan', 'reza.kurniawan@sentra.demo.example'],
                'learners' => [
                    ['Ayu Wulandari', 'ayu.wulandari@sentra.demo.example', 'Engineering', true],
                    ['Bima Aditya', 'bima.aditya@sentra.demo.example', 'Security Operations', true],
                    ['Niken Larasati', 'niken.larasati@sentra.demo.example', 'Product', true],
                    ['Yoga Permana', 'yoga.permana@sentra.demo.example', 'Technical Support', false],
                ],
            ],
        ];

        $enterprise = Package::where('slug', 'enterprise')->sole();
        $actors = [];
        foreach ($definitions as $definition) {
            $tenant = Tenant::create(['name' => $definition['name'], 'slug' => $definition['slug'], 'status' => 'active']);
            $tenant->forceFill(['onboarding_completed_at' => now()])->save();
            Subscription::create([
                'tenant_id' => $tenant->id, 'package_id' => $enterprise->id, 'kind' => 'standard',
                'status' => 'active', 'started_at' => now()->subDay(),
            ]);
            $admin = $this->user($tenant, ...$definition['admin'], role: UserRole::TenantAdmin);
            $learners = collect($definition['learners'])->map(function (array $learner) use ($tenant): User {
                [$name, $email, $department, $visible] = $learner;
                $user = $this->user($tenant, $name, $email, UserRole::User, $visible);
                $unit = OrganizationalUnit::create([
                    'tenant_id' => $tenant->id,
                    'code' => str($department)->slug()->value(),
                    'name' => $department,
                    'is_active' => true,
                ]);
                DB::table('organizational_unit_memberships')->insert([
                    'tenant_id' => $tenant->id, 'organizational_unit_id' => $unit->id, 'user_id' => $user->id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return $user;
            });
            $actors[$definition['name']] = compact('tenant', 'admin', 'learners');
        }

        $primary = $actors['PT Nusantara Digital'];
        $this->seedAwareness($platform, $enterprise, $actors);

        // Reuse the curated standalone catalogue. It expects the compatibility
        // primary slug/email only during provisioning; both are renamed below.
        $this->call(CtfDemoSeeder::class);
        $primary['tenant']->forceFill(['slug' => self::PRIMARY_TENANT_SLUG])->save();
        $primary['admin']->forceFill(['email' => self::PRIMARY_ADMIN_EMAIL])->save();
        $this->seedCtfEvent($platform, $primary['admin']->fresh(), $primary['learners']);
        $this->seedCtfLeaderboard($primary['learners']);

        $content = new TtxContentSeeder;
        foreach ($actors as $actor) {
            $content->provisionFlagshipScenario($actor['tenant']->fresh());
        }
        $this->seedPrimaryTtx($primary['tenant']->fresh(), $primary['admin']->fresh(), $primary['learners']->first());
    }

    private function user(Tenant $tenant, string $name, string $email, UserRole $role, bool $leaderboard = true): User
    {
        $user = User::create([
            'name' => $name, 'email' => $email, 'password' => 'password', 'role' => $role,
            'tenant_id' => $tenant->id, 'is_active' => true, 'show_on_leaderboard' => $leaderboard,
        ]);
        $user->forceFill(['email_verified_at' => now()])->save();

        return $user;
    }

    /** @param array<string, array{tenant: Tenant, admin: User, learners: Collection<int, User>}> $actors */
    private function seedAwareness(User $platform, Package $package, array $actors): void
    {
        $course = Course::forceCreate(['code' => 'phishing-finance-flagship-demo', 'next_version_number' => 2, 'created_by' => $platform->id]);
        $version = CourseVersion::forceCreate([
            'course_id' => $course->id, 'version_number' => 1, 'state' => 'draft',
            'title' => 'Waspada Phishing untuk Tim Finance',
            'description' => 'Pelatihan praktis untuk mengenali permintaan pembayaran palsu, memverifikasi pengirim, dan melaporkan insiden.',
            'learning_objectives' => ['Mengenali indikator phishing', 'Memverifikasi permintaan pembayaran', 'Melaporkan insiden melalui kanal resmi'],
            'estimated_duration_minutes' => 12, 'created_by' => $platform->id,
        ]);
        $module = CourseModule::forceCreate([
            'course_version_id' => $version->id, 'title' => 'Phishing dan Rekayasa Sosial',
            'description' => 'Simulasi keputusan yang relevan untuk pekerjaan Finance.', 'position' => 1,
        ]);
        $makeAssessment = function (string $purpose, string $title, int $position, int $passingScore) use ($module, $version): void {
            $item = LearningItem::forceCreate([
                'course_module_id' => $module->id, 'type' => 'quiz', 'title' => $title,
                'position' => $position, 'is_required' => true, 'estimated_duration_seconds' => 180,
            ]);
            $quiz = Quiz::forceCreate([
                'training_module_id' => null, 'course_version_id' => $version->id, 'purpose' => null,
                'title' => $title, 'passing_score' => $passingScore, 'duration_minutes' => 10, 'is_active' => true,
            ]);
            QuizPlacement::forceCreate([
                'learning_item_id' => $item->id, 'quiz_id' => $quiz->id, 'purpose' => $purpose,
                'base_attempt_limit' => $purpose === 'pretest' ? 1 : 3,
                'learner_instructions' => $purpose === 'pretest'
                    ? 'Jawab sesuai pemahaman awal Anda. Hasil ini menjadi baseline dan tidak menentukan kelulusan.'
                    : 'Gunakan prinsip verifikasi, kanal resmi, dan pelaporan insiden.',
            ]);
            foreach ([
                ['Permintaan perubahan rekening vendor datang lewat email mendesak. Apa langkah pertama?', ['Langsung ubah agar pembayaran tidak terlambat', 'Verifikasi lewat kanal resmi yang sudah tercatat'], 1],
                ['Tautan login menampilkan domain yang mirip tetapi tidak sama. Apa tindakan aman?', ['Buka melalui bookmark atau portal resmi', 'Tetap login karena logo terlihat benar'], 0],
                ['Pengirim meminta OTP untuk konfirmasi invoice. Apa respons yang tepat?', ['Berikan agar proses cepat selesai', 'Tolak, simpan bukti, dan laporkan'], 1],
                ['Setelah menemukan email phishing, apa langkah penutup yang benar?', ['Hapus tanpa memberi tahu siapa pun', 'Laporkan melalui kanal insiden resmi'], 1],
            ] as $index => [$question, $options, $correct]) {
                $quiz->questions()->create([
                    'position' => $index + 1, 'question' => $question, 'options' => $options,
                    'correct_index' => $correct, 'explanation' => 'Gunakan verifikasi independen dan kanal resmi.',
                ]);
            }
        };
        DB::transaction(function () use ($makeAssessment, $module): void {
            DB::statement('SET CONSTRAINTS ALL DEFERRED');
            $makeAssessment('pretest', 'Pretest: Kenali Risiko Phishing', 1, 100);
            $article = LearningItem::forceCreate([
                'course_module_id' => $module->id, 'type' => 'article', 'title' => 'Verifikasi Sebelum Membayar',
                'position' => 2, 'is_required' => true, 'estimated_duration_seconds' => 300,
            ]);
            ArticleContent::forceCreate([
                'learning_item_id' => $article->id,
                'content_html' => '<h2>Jeda, verifikasi, lalu proses</h2><p>Serangan terhadap tim Finance sering memakai urgensi, penyamaran pimpinan, dan perubahan rekening vendor.</p><h3>Checklist sebelum pembayaran</h3><ul><li>Periksa domain pengirim dan konteks percakapan.</li><li>Konfirmasi perubahan rekening melalui kanal kedua.</li><li>Jangan pernah membagikan OTP atau kata sandi.</li><li>Simpan bukti dan laporkan insiden.</li></ul>',
            ]);
            $makeAssessment('posttest', 'Posttest: Respons Aman Finance', 3, 75);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });
        $version->forceFill(['state' => 'published', 'published_by' => $platform->id, 'published_at' => now()])->save();
        $course->forceFill(['current_published_version_id' => $version->id])->save();
        $package->courses()->attach($course->id, ['created_by' => $platform->id, 'created_at' => now()]);

        foreach ($actors as $actor) {
            foreach ($actor['learners'] as $learner) {
                CourseAssignment::forceCreate([
                    'tenant_id' => $actor['tenant']->id, 'learner_id' => $learner->id,
                    'course_id' => $course->id, 'course_version_id' => $version->id,
                    'assigned_by' => $actor['admin']->id, 'status' => 'assigned', 'assigned_at' => now()->subDay(),
                ]);
            }
        }
    }

    private function seedCtfEvent(User $platform, User $admin, Collection $learners): void
    {
        $flag = 'FLAG{securaware-pay.example}';
        $data = [
            'title' => 'Investigasi Phishing Event',
            'description' => "Analisis email sintetis berikut dan tentukan domain tujuan yang mencurigakan.\n\nDari: Tim Keuangan <billing@securaware.example>\nBalas-Ke: payments@securaware-pay.example\nSubjek: Tindakan segera: invoice INV-2048 tertunda\nTautan terlihat: https://portal.securaware.example/invoice/INV-2048\nTujuan tautan: hxxps://securaware-pay.example/session/INV-2048\nLampiran yang disebut: Invoice_November.html (simulasi; tidak ada berkas yang dapat dibuka)\n\nMasukkan domain tujuan mencurigakan dalam format FLAG{domain}.",
            'category' => 'phishing', 'difficulty' => 'advanced', 'points' => 375, 'flag' => $flag,
            'hints' => [],
            'review' => [
                'solution_explanation_html' => '<p>Domain securaware-pay.example berbeda dari domain resmi dan muncul pada Balas-Ke serta tujuan tautan.</p>',
                'security_concept_html' => '<p>Validasi domain pengirim, Balas-Ke, tujuan tautan, urgensi, dan tipe lampiran.</p>',
                'common_mistakes_html' => '<p>Memercayai nama tampilan atau teks tautan tanpa memeriksa domain tujuan.</p>',
                'remediation_html' => '<p>Jangan membuka tautan atau lampiran; laporkan melalui kanal resmi.</p>',
            ],
        ];
        $authoring = app(CtfAuthoringService::class);
        $challenge = $authoring->create($platform, $data);
        $versionId = (int) DB::connection('pgsql_owner')->table('ctf_challenge_versions')
            ->where('challenge_id', $challenge->id)->where('state', 'draft')->value('id');
        $authoring->publish($platform, $challenge->id, $versionId, $flag);

        $events = app(CtfEventService::class);
        $event = $events->createDraft(
            $admin, CtfEventMode::Individual, 'Event Aktif: Investigasi Individu',
            'Investigasi artefak phishing sintetis dengan grading server-authoritative.', now()->subHour(), now()->addDays(30),
        );
        $events->addChallenge($admin, $event, CtfChallenge::on('pgsql_owner')->findOrFail($challenge->id));
        foreach ($learners as $learner) {
            $events->addParticipant($admin, $event, $learner);
        }
        $event = $events->schedule($admin, $event);
        $events->reconcileTimeState($admin, $event, now());
    }

    private function seedCtfLeaderboard(Collection $learners): void
    {
        $challenges = CtfChallenge::on('pgsql_owner')->whereIn('title', [
            'SecurAware Demo — Parameter Objek Tidak Sah',
            'SecurAware Demo — Pola Login Tidak Wajar',
        ])->get()->keyBy('title');
        $grading = app(CtfGradingService::class);
        $grading->grade($learners[1], $challenges['SecurAware Demo — Parameter Objek Tidak Sah'], 'SECURAWARE{otorisasi_objek_server}');
        $grading->grade($learners[2], $challenges['SecurAware Demo — Parameter Objek Tidak Sah'], 'SECURAWARE{otorisasi_objek_server}');
        $grading->grade($learners[2], $challenges['SecurAware Demo — Pola Login Tidak Wajar'], 'SECURAWARE{naya_password_spraying}');
    }

    private function seedPrimaryTtx(Tenant $tenant, User $admin, User $andi): void
    {
        $exercise = TtxExercise::where('tenant_id', $tenant->id)
            ->where('title', TtxContentSeeder::FLAGSHIP_TITLE)->sole();
        $exercise->forceFill([
            'title' => 'Credential compromise affecting Finance operations',
            'scenario' => 'Aktivitas tidak wajar pada akun Finance mengancam persetujuan transaksi dan kesinambungan operasi PT Nusantara Digital.',
        ])->save();
        $service = app(TtxSessionService::class);
        $session = $service->create($admin, $exercise->fresh(), 'Sesi Utama: Kompromi Kredensial Finance');
        $team = $service->createTeam($admin, $session, 'Tim Respons Finance', 'Security, TI, Finance, dan Operasional');
        $service->updateTeamResponsibilities($admin, $session, $team->id, 'Menilai dampak, mengoordinasikan containment, dan menjaga operasi Finance.');
        $service->assignParticipant($admin, $session, $andi, $team);
        foreach (PlaybookPhaseStructure::relevantKeys($session->playbook_snapshot, $session->exercise_snapshot) as $phaseKey) {
            $service->assignResponsibility($admin, $session, $team->id, $phaseKey, 'primary');
        }
        $service->markReady($admin, $session);
    }
}
