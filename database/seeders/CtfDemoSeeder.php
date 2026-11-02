<?php

namespace Database\Seeders;

use App\Enums\CtfEventMode;
use App\Enums\CtfEventStatus;
use App\Models\CtfChallenge;
use App\Models\CtfEvent;
use App\Models\User;
use App\Services\CtfAuthoringService;
use App\Services\CtfEventService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class CtfDemoSeeder extends Seeder
{
    private const EVENT_TITLE = 'SecurAware Security Challenge';

    public function run(): void
    {
        if (! app()->environment(['local', 'testing', 'flagship-demo'])) {
            throw new LogicException('CtfDemoSeeder hanya boleh dijalankan pada environment local atau testing.');
        }

        $platform = User::query()->where('email', 'superadmin@platform.local')->firstOrFail();
        $admin = User::query()->where('email', 'admin@acme.local')->firstOrFail();
        $learners = User::query()
            ->where('tenant_id', $admin->tenant_id)
            ->where('role', 'user')
            ->where('is_active', true)
            ->orderBy('id')
            ->take(3)
            ->get();
        if ($learners->isEmpty()) {
            throw new LogicException('Demo CTF memerlukan minimal satu learner Acme aktif.');
        }

        $authoring = app(CtfAuthoringService::class);
        $challenges = collect($this->challengeDefinitions())
            ->map(fn (array $definition): CtfChallenge => $this->ensurePublishedChallenge($authoring, $platform, $definition));

        $eventChallenges = $challenges->filter(fn (CtfChallenge $challenge): bool => in_array($challenge->title, [
            'SecurAware Demo — Parameter Objek Tidak Sah',
            'SecurAware Demo — Pola Login Tidak Wajar',
            'SecurAware Demo — Jejak Identitas Digital',
        ], true))->values();

        $events = app(CtfEventService::class);
        $event = CtfEvent::query()
            ->where('tenant_id', $admin->tenant_id)
            ->where('title', self::EVENT_TITLE)
            ->first();

        if ($event === null) {
            $event = $events->createDraft(
                $admin,
                CtfEventMode::Individual,
                self::EVENT_TITLE,
                'Simulasi singkat untuk mempraktikkan analisis web, log autentikasi, dan investigasi sumber terbuka secara aman.',
                now()->addDay()->startOfHour(),
                now()->addDays(8)->startOfHour(),
            );
        }

        if ($event->status === CtfEventStatus::Draft) {
            foreach ($eventChallenges as $challenge) {
                $exists = DB::table('ctf_event_challenges')
                    ->where('event_id', $event->id)
                    ->where('challenge_id', $challenge->id)
                    ->exists();
                if (! $exists) {
                    $events->addChallenge($admin, $event, $challenge);
                }
            }
            foreach ($learners as $learner) {
                $exists = DB::table('ctf_event_participants')
                    ->where('event_id', $event->id)
                    ->where('user_id', $learner->id)
                    ->exists();
                if (! $exists) {
                    $events->addParticipant($admin, $event, $learner);
                }
            }
            $events->schedule($admin, $event);
        }
    }

    /** @param array<string, mixed> $definition */
    private function ensurePublishedChallenge(
        CtfAuthoringService $authoring,
        User $platform,
        array $definition,
    ): CtfChallenge {
        $existing = CtfChallenge::on('pgsql_owner')->where('title', $definition['title'])->first();
        if ($existing !== null && $existing->current_published_version_id !== null) {
            return $existing;
        }
        if ($existing !== null && $existing->lifecycle_state === 'archived') {
            throw new LogicException("Challenge demo yang diarsipkan tidak boleh dibuat ulang: {$definition['title']}");
        }

        $flag = (string) $definition['flag'];
        $content = $definition;
        unset($content['flag']);

        if ($existing === null) {
            $existing = $authoring->create($platform, [...$content, 'flag' => $flag]);
        }

        $draft = DB::connection('pgsql_owner')->table('ctf_challenge_versions')
            ->where('challenge_id', $existing->id)
            ->where('state', 'draft')
            ->first();
        if ($draft === null) {
            throw new LogicException("Challenge demo tidak memiliki Draft yang dapat diterbitkan: {$definition['title']}");
        }
        $authoring->updateDraft($platform, $existing->id, (int) $draft->id, [...$content, 'flag' => $flag]);
        $authoring->publish($platform, $existing->id, (int) $draft->id, $flag);

        return CtfChallenge::on('pgsql_owner')->findOrFail($existing->id);
    }

    /** @return list<array<string, mixed>> */
    private function challengeDefinitions(): array
    {
        return [
            [
                'title' => 'SecurAware Demo — Parameter Objek Tidak Sah',
                'description' => "Skenario: portal tiket internal menampilkan URL /tickets/1042, tetapi akun Anda hanya berhak melihat tiket 1041.\nTujuan: tentukan kontrol akses yang harus memvalidasi kepemilikan objek pada server.\nData aman: request GET /tickets/1042 mengembalikan 200 untuk akun yang tidak terkait.",
                'category' => 'web_security',
                'difficulty' => 'beginner',
                'points' => 100,
                'flag' => 'SECURAWARE{otorisasi_objek_server}',
                'hints' => [[
                    'position' => 1,
                    'title' => 'Fokus pemeriksaan',
                    'body_html' => '<p>Bandingkan autentikasi pengguna dengan otorisasi terhadap objek tiket tertentu.</p>',
                    'unlock_after_incorrect_attempts' => 1,
                ]],
                'review' => $this->review(
                    'Jawaban menekankan bahwa server harus memeriksa apakah tiket 1042 memang dimiliki atau diizinkan untuk pengguna aktif.',
                    'IDOR terjadi ketika referensi objek dapat diubah tanpa pemeriksaan otorisasi per objek.',
                    'Terapkan policy server-side, gunakan identifier yang tidak mudah ditebak sebagai pertahanan tambahan, dan uji akses lintas akun.',
                ),
            ],
            [
                'title' => 'SecurAware Demo — Pola Login Tidak Wajar',
                'description' => "Skenario: tim SOC menerima ringkasan autentikasi lima menit.\nTujuan: identifikasi akun dengan pola password spraying.\nData aman: 09:10 akun dina gagal 1 kali; 09:11 akun rafi gagal 1 kali; 09:12 akun naya gagal 1 kali; seluruh kegagalan berasal dari 198.51.100.24 dan diikuti login berhasil akun naya.",
                'category' => 'log_analysis',
                'difficulty' => 'intermediate',
                'points' => 200,
                'flag' => 'SECURAWARE{naya_password_spraying}',
                'hints' => [[
                    'position' => 1,
                    'title' => 'Korelasi sumber',
                    'body_html' => '<p>Kelompokkan kegagalan berdasarkan alamat sumber, lalu cari keberhasilan setelah rangkaian kegagalan.</p>',
                    'unlock_after_incorrect_attempts' => 1,
                ]],
                'review' => $this->review(
                    'Alamat sumber yang sama mencoba beberapa akun dan kemudian berhasil pada akun naya, sehingga akun tersebut perlu diinvestigasi.',
                    'Password spraying menggunakan sedikit tebakan pada banyak akun untuk menghindari lockout per akun.',
                    'Aktifkan MFA, korelasikan autentikasi lintas akun, blokir sumber berisiko, dan reset kredensial akun terdampak.',
                ),
            ],
            [
                'title' => 'SecurAware Demo — Metadata Dokumen Bocor',
                'description' => "Skenario: dokumen publik memiliki metadata Author=finance-admin dan LastSavedBy=contractor-lia.\nTujuan: tentukan artefak sensitif yang perlu dibersihkan sebelum publikasi.\nData aman: hanya metadata teks simulasi; tidak ada berkas eksternal yang perlu diunduh.",
                'category' => 'forensics',
                'difficulty' => 'beginner',
                'points' => 125,
                'flag' => 'SECURAWARE{bersihkan_metadata_dokumen}',
                'hints' => [],
                'review' => $this->review(
                    'Nama akun internal pada metadata merupakan artefak yang harus dihapus sebelum dokumen dipublikasikan.',
                    'Metadata dapat mengungkap identitas, perangkat, jalur berkas, dan riwayat penyuntingan.',
                    'Gunakan document inspector, proses sanitasi publikasi, dan verifikasi ulang hasil ekspor.',
                ),
            ],
            [
                'title' => 'SecurAware Demo — Pesan Terenkripsi Sederhana',
                'description' => "Skenario: catatan respons insiden berisi teks Base64 U0VDVVJBV0FSRQ==.\nTujuan: kenali bahwa encoding bukan enkripsi dan pulihkan teks untuk memvalidasi konteks.\nData aman: string lokal tanpa rahasia organisasi.",
                'category' => 'basic_cryptography',
                'difficulty' => 'beginner',
                'points' => 100,
                'flag' => 'SECURAWARE{encoding_bukan_enkripsi}',
                'hints' => [[
                    'position' => 1,
                    'title' => 'Kenali format',
                    'body_html' => '<p>Karakter dan padding sama dengan pola encoding Base64.</p>',
                    'unlock_after_incorrect_attempts' => 1,
                ]],
                'review' => $this->review(
                    'String dapat didekode menjadi SECURAWARE; proses ini tidak memerlukan kunci kriptografi.',
                    'Encoding mengubah representasi data, sedangkan enkripsi melindungi kerahasiaan menggunakan kunci.',
                    'Jangan gunakan encoding untuk melindungi data sensitif; gunakan algoritma dan pengelolaan kunci yang disetujui.',
                ),
            ],
            [
                'title' => 'SecurAware Demo — Jejak Identitas Digital',
                'description' => "Skenario: sebuah akun dukungan mengaku resmi. Profilnya dibuat kemarin, menggunakan domain securaware-help.example, sedangkan dokumentasi organisasi menyebut securaware.example.\nTujuan: nilai indikator sumber terbuka tanpa menghubungi target eksternal.\nData aman: seluruh domain menggunakan namespace .example.",
                'category' => 'osint',
                'difficulty' => 'intermediate',
                'points' => 175,
                'flag' => 'SECURAWARE{domain_tiruan_teridentifikasi}',
                'hints' => [[
                    'position' => 1,
                    'title' => 'Bandingkan identitas',
                    'body_html' => '<p>Periksa perbedaan domain yang diklaim dengan domain resmi pada dokumentasi.</p>',
                    'unlock_after_incorrect_attempts' => 1,
                ]],
                'review' => $this->review(
                    'Domain bantuan berbeda dari domain resmi dan usia profil sangat baru, sehingga identitas harus dianggap tidak terverifikasi.',
                    'OSINT defensif menggabungkan indikator publik untuk menilai keaslian tanpa berinteraksi dengan target.',
                    'Gunakan kanal resmi, dokumentasikan indikator, dan laporkan akun tiruan kepada tim keamanan.',
                ),
            ],
        ];
    }

    /** @return array<string, string|null> */
    private function review(string $solution, string $concept, string $remediation): array
    {
        return [
            'solution_explanation_html' => "<p>{$solution}</p>",
            'security_concept_html' => "<p>{$concept}</p>",
            'common_mistakes_html' => '<p>Mengandalkan satu indikator tanpa memvalidasi konteks dan otorisasi.</p>',
            'remediation_html' => "<p>{$remediation}</p>",
        ];
    }
}
