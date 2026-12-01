<?php

namespace Database\Seeders\Data;

final class PortfolioTtxContent
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            [
                'tenant_slug' => 'pt-nusantara-digital',
                'title' => 'TTX-01 — Kompromi Akun Finance & Fraud Pembayaran',
                'playbook_title' => 'Playbook Respons Kompromi Akun Finance',
                'playbook_description' => 'Panduan fasilitator untuk diskusi respons lintas fungsi terhadap kompromi akun dan perubahan pembayaran.',
                'scenario' => 'Selasa pukul 09.00, seorang manajer keuangan mengaku menerima tiga permintaan MFA yang tidak ia lakukan. Akun tersebut dipakai untuk persetujuan invoice. Pembayaran pemasok kritis harus diselesaikan sebelum pukul 14.00. Belum ada bukti pasti kredensial dicuri. Log identitas tersedia bagi responder; incident owner belum ditunjuk.',
                'objectives' => "EX-1 validasi kejadian\nEX-2 penetapan penanggung jawab\nEX-3 containment akun/transaksi\nEX-4 koordinasi Finance–Security–IT\nEX-5 komunikasi faktual\nEX-6 recovery dan perbaikan",
                'scope' => '±45 menit · Finance, HR/Operasional, Security, dan IT · fasilitator: Maya Santoso',
                'injects' => [
                    [
                        'order' => 1,
                        'title' => '09.15 — MFA Fatigue',
                        'description' => <<<'INJECT'
Situasi:
Sistem identitas mencatat lima permintaan MFA yang gagal lalu satu login dari perangkat yang belum dikenal. Pemilik akun menyatakan tidak pernah menyetujui MFA.

Fakta yang diketahui:
- Belum terbukti ada penggunaan akun tidak sah.
- Pembayaran pemasok kritis harus selesai sebelum pukul 14.00.
- Log identitas tersedia bagi responder.
- Incident owner belum ditunjuk.

Pertanyaan diskusi:
Informasi apa yang divalidasi dalam 15 menit, siapa incident owner, dan apa tindakan proporsional sambil menunggu bukti?
INJECT,
                        'capability_codes' => ['EX-1', 'EX-2'],
                        'facilitator_guidance' => 'Susun timeline, minta Security/IT memeriksa aktivitas sesi dan konteks login, lindungi akun sesuai otorisasi, klasifikasikan severity sementara, identifikasi ketergantungan operasional.',
                        'common_mistakes' => 'Mengumumkan pencurian data yang belum dibuktikan atau mengabaikan anomali karena tidak ada uang berpindah.',
                    ],
                    [
                        'order' => 2,
                        'title' => '09.40 — Perubahan Rekening Vendor',
                        'description' => <<<'INJECT'
Situasi:
Ada permintaan perubahan rekening pemasok dari akun Finance manager yang dicurigai. Perubahan belum lolos persetujuan kedua.

Fakta yang diketahui:
- Kontak resmi vendor dari master data masih dapat dihubungi.
- Persetujuan kedua belum diberikan.
- Pembayaran lain tetap berjalan dan tidak terdampak perubahan ini.

Pertanyaan diskusi:
Transaksi mana yang perlu ditahan, bagaimana memverifikasi pemasok secara independen, dan bagaimana pembayaran lain tetap berjalan?
INJECT,
                        'capability_codes' => ['EX-2', 'EX-3', 'EX-4'],
                        'facilitator_guidance' => 'Tahan perubahan berisiko spesifik, gunakan callback ke nomor vendor tepercaya, catat ID transaksi dan approver, jaga bukti pesan, amankan sesi mencurigakan lewat pihak berwenang, aktifkan approver alternatif.',
                        'common_mistakes' => 'Menyetujui karena email masih dalam thread lama atau menghentikan semua pembayaran tanpa penilaian.',
                    ],
                    [
                        'order' => 3,
                        'title' => '10.25 — Mailbox Rule & Kekhawatiran Pemasok',
                        'description' => <<<'INJECT'
Situasi:
Ditemukan aturan auto-forward email ke alamat eksternal yang tidak dikenal. Dua dokumen tampak dibuka oleh sesi yang sedang diinvestigasi.

Fakta yang diketahui:
- Belum terbukti dokumen diunduh atau dikirim keluar.
- Seorang pemasok menelepon karena menerima instruksi pembayaran yang bertentangan.
- Log dan bukti pesan tersedia bagi responder.

Pertanyaan diskusi:
Bagaimana mempertahankan bukti, menentukan cakupan dampak, dan menyiapkan holding statement yang akurat?
INJECT,
                        'capability_codes' => ['EX-1', 'EX-4', 'EX-5'],
                        'facilitator_guidance' => 'Lakukan containment akun/mailbox yang diotorisasi, identifikasi klasifikasi dua dokumen, simpan log, libatkan Privacy/Legal bila relevan, bedakan fakta akses dari dugaan exfiltration.',
                        'common_mistakes' => 'Mengatakan “semua data dicuri” atau menjamin “tidak ada kompromi” tanpa verifikasi.',
                    ],
                    [
                        'order' => 4,
                        'title' => '13.30 — Kembali ke Operasi Normal',
                        'description' => <<<'INJECT'
Situasi:
Sesi mencurigakan sudah dicabut; tidak tampak aktivitas mencurigakan baru. Beberapa invoice masih diproses melalui persetujuan manual alternatif.

Fakta yang diketahui:
- Finance manager meminta pemulihan akses penuh.
- Persetujuan manual alternatif sedang digunakan untuk beberapa invoice.
- Pemeriksaan persistence dan kelemahan kontrol pembayaran belum selesai.

Pertanyaan diskusi:
Apa kriteria pemulihan, siapa menyetujui, dan apa tindakan 24 jam serta 30 hari?
INJECT,
                        'capability_codes' => ['EX-3', 'EX-5', 'EX-6'],
                        'facilitator_guidance' => 'Pastikan pemulihan identitas, pengaturan MFA ulang yang aman, pemeriksaan aturan mailbox dan master pembayaran, pemantauan tambahan, rekonsiliasi pengecualian, dan komunikasi perkembangan.',
                        'common_mistakes' => 'Memulihkan sebelum memeriksa persistence mechanism dan kelemahan kontrol pembayaran.',
                    ],
                ],
                'debrief' => 'Kapan penilaian severity berubah? Kontrol apa yang mencegah pembayaran tidak sah? Apakah setiap keputusan memiliki pemilik dan tenggat? Bukti apa masih belum diketahui?',
                'action_examples' => 'Contoh action item fasilitator, bukan hasil yang sudah dikerjakan: audit pengecualian dual approval — Finance Lead, 14 hari; latihan pencabutan sesi — IT/Security, 30 hari; pembaruan prosedur callback perubahan rekening — Procurement, 30 hari.',
            ],
            [
                'tenant_slug' => 'sentra-teknologi-indonesia',
                'title' => 'TTX-02 — Ransomware pada Layanan Bisnis Kritis',
                'playbook_title' => 'Playbook Ransomware dan Recovery Layanan Kritis',
                'playbook_description' => 'Panduan fasilitator untuk menimbang containment, kesinambungan layanan, backup, dan pemulihan ransomware.',
                'scenario' => 'Rabu 08.10, layanan pengelolaan pesanan internal tidak dapat diakses. Monitoring mendeteksi banyak perubahan file pada satu host aplikasi. Muncul pesan tebusan dalam direktori kerja bersama. Layanan ini kritis, tetapi belum ada bukti data pelanggan diambil. Backup offline tersedia; latihan restore terakhir sudah beberapa bulan lalu.',
                'objectives' => "EX-1 validasi alert dan aset\nEX-2 incident ownership\nEX-3 containment terotorisasi\nEX-4 koordinasi SOC–Engineering–Operations\nEX-5 komunikasi dampak yang terverifikasi\nEX-6 restore bertahap dan perbaikan",
                'scope' => '±45 menit · SOC, Engineering, Operations, dan Customer Support · fasilitator: Reza Kurniawan',
                'injects' => [
                    [
                        'order' => 1,
                        'title' => '08.20 — Deteksi Awal',
                        'description' => <<<'INJECT'
Situasi:
Endpoint monitoring mendeteksi perubahan file mencurigakan pada satu host serta satu koneksi yang gagal menuju endpoint administrasi backup.

Fakta yang diketahui:
- Cakupan kompromi belum diketahui.
- Belum ada bukti bahwa backup telah dikompromikan.
- Layanan pengelolaan pesanan internal terdampak.

Pertanyaan diskusi:
Log dan aset apa yang diperiksa responden berwenang terlebih dahulu, siapa incident commander, dan kapan pemilik layanan diberi informasi?
INJECT,
                        'capability_codes' => ['EX-1', 'EX-2'],
                        'facilitator_guidance' => 'Inventaris aset dan timeline alert, peta ketergantungan layanan, penetapan pemilik, assessment severity dengan pemisahan fakta dan asumsi.',
                        'common_mistakes' => 'Menganggap backup sudah terkompromi hanya karena koneksi gagal.',
                    ],
                    [
                        'order' => 2,
                        'title' => '08.45 — Trade-off Isolasi',
                        'description' => <<<'INJECT'
Situasi:
Tim jaringan dapat mengisolasi host aplikasi yang diduga terdampak, tetapi order entry otomatis terhenti.

Fakta yang diketahui:
- Customer Support memiliki prosedur intake offline yang disetujui.
- Pemilik kewenangan isolasi perlu ditetapkan.
- Dampak operasional dan audit trail perlu dikelola.

Pertanyaan diskusi:
Siapa yang mengotorisasi isolasi, apa indikator pengambilan keputusan, dan bagaimana continuity dijalankan tanpa kehilangan audit?
INJECT,
                        'capability_codes' => ['EX-3', 'EX-4'],
                        'facilitator_guidance' => 'Tentukan isolasi proporsional, pelestarian artefak, catatan dampak, fallback yang disetujui, pencatatan pengecualian, dan checkpoint evaluasi.',
                        'common_mistakes' => 'Tetap mengoperasikan host terpapar tanpa risk assessment atau mematikan semua sistem secara acak.',
                    ],
                    [
                        'order' => 3,
                        'title' => '10.30 — Backup Belum Teruji',
                        'description' => <<<'INJECT'
Situasi:
Backup tersedia, tetapi kelayakan restore belum diperiksa. Pimpinan meminta layanan aktif dalam 30 menit.

Fakta yang diketahui:
- Pemasok eksternal menawarkan alat decryptor yang belum diverifikasi.
- Integritas dan recency backup belum dikonfirmasi.
- Jalur kompromi perlu dipastikan sudah dikendalikan.

Pertanyaan diskusi:
Apa yang harus dipastikan sebelum pemulihan dan janji layanan apa yang boleh disampaikan?
INJECT,
                        'capability_codes' => ['EX-3', 'EX-5', 'EX-6'],
                        'facilitator_guidance' => 'Validasi integritas serta recency backup, konfirmasi containment, restore bertahap dalam lingkungan terkendali, tolak alat tidak dipercaya, berikan holding update berbasis fakta, dan tetapkan pemilik risiko residual.',
                        'common_mistakes' => 'Menyatakan pemulihan sukses hanya karena file backup ada.',
                    ],
                    [
                        'order' => 4,
                        'title' => '14.00 — Pemulihan Terkendali',
                        'description' => <<<'INJECT'
Situasi:
Sebagian layanan kembali berjalan setelah restore yang diverifikasi. Pesanan dapat dicatat, tetapi pesanan manual belum direkonsiliasi dan pemantauan tambahan masih dibutuhkan.

Fakta yang diketahui:
- Pemulihan saat ini masih parsial.
- Pesanan manual belum direkonsiliasi.
- Monitoring tambahan masih diperlukan.

Pertanyaan diskusi:
Apakah partial availability sudah cukup, siapa yang menyetujuinya, dan kapan insiden boleh ditutup?
INJECT,
                        'capability_codes' => ['EX-4', 'EX-5', 'EX-6'],
                        'facilitator_guidance' => 'Validasi layanan, tetapkan penanggung jawab rekonsiliasi, periode monitoring, pembaruan pelanggan, kriteria pemulihan penuh, dan action item 30 hari.',
                        'common_mistakes' => 'Menutup insiden sebelum memeriksa integritas data dan pekerjaan manual tertunda.',
                    ],
                ],
                'debrief' => 'Bagaimana tim menimbang containment dan availability? Apakah keberadaan backup dibedakan dari kemampuan restore? Apakah fallback operasional diuji?',
                'action_examples' => 'Contoh action item fasilitator, bukan hasil yang sudah dikerjakan: latihan restore berkala — Infrastructure, 30 hari; checklist rekonsiliasi pesanan — Operations, 14 hari; matriks kewenangan isolasi — Security/Engineering, 21 hari.',
            ],
            [
                'tenant_slug' => 'arunika-services',
                'title' => 'TTX-03 — Paparan Data Pelanggan & Koordinasi Privacy Response',
                'playbook_title' => 'Playbook Paparan Data Pelanggan dan Privacy Response',
                'playbook_description' => 'Panduan fasilitator untuk menilai paparan data berdasarkan fakta, membatasi akses, dan mengoordinasikan respons Privacy.',
                'scenario' => 'Kamis 10.05, Customer Success melaporkan bahwa spreadsheet berisi data pelanggan tersedia melalui link dengan izin “anyone with the link”. Link dibuat saat penyusunan laporan mendesak. Belum diketahui siapa saja di luar tim yang membukanya. Log dan riwayat pengaturan berbagi tersedia. Belum dilakukan penilaian kategori hukum atau kewajiban notifikasi.',
                'objectives' => "EX-1 menetapkan fakta/cakupan\nEX-2 menunjuk pemilik penanganan\nEX-3 membatasi paparan sambil menjaga bukti\nEX-4 melibatkan Security–Privacy/Legal–pemilik layanan\nEX-5 komunikasi yang akurat\nEX-6 pembenahan kontrol sharing",
                'scope' => '±45 menit · Customer Success, People Operations, Security, Privacy/Legal · fasilitator: Nadia Kusuma',
                'injects' => [
                    [
                        'order' => 1,
                        'title' => '10.15 — Link Tanpa Pembatasan',
                        'description' => <<<'INJECT'
Situasi:
File memuat nama pelanggan, alamat email, dan nomor referensi support sebagian. Link publik aktif selama 25 menit.

Fakta yang diketahui:
- Pemilik file menggunakan link saat penyusunan laporan mendesak.
- Log dan riwayat pengaturan berbagi tersedia.
- Belum diketahui siapa saja yang membuka link.

Pertanyaan diskusi:
Tindakan containment apa yang dapat dilakukan secara sah sekarang, bukti apa yang perlu disimpan, dan siapa pemimpin penilaian dampak?
INJECT,
                        'capability_codes' => ['EX-1', 'EX-2', 'EX-3'],
                        'facilitator_guidance' => 'Batasi izin akses dengan otorisasi, simpan log, klasifikasikan data, identifikasi penerima semula dan akses yang terekam, lalu tunjuk incident owner.',
                        'common_mistakes' => 'Menganggap tidak ada akses hanya karena belum ada komplain.',
                    ],
                    [
                        'order' => 2,
                        'title' => '11.00 — Akses dari IP Eksternal',
                        'description' => <<<'INJECT'
Situasi:
Log menunjukkan satu akses dari IP eksternal, tetapi pemilik IP tidak diketahui.

Fakta yang diketahui:
- Tidak ada bukti pasti file diunduh atau dipakai kembali.
- Customer Support bertanya apakah semua pelanggan harus segera diberi tahu.
- Kategori hukum dan kewajiban notifikasi belum dinilai.

Pertanyaan diskusi:
Bagaimana menjelaskan dampak potensial secara proporsional dan melakukan eskalasi yang benar?
INJECT,
                        'capability_codes' => ['EX-1', 'EX-4'],
                        'facilitator_guidance' => 'Bedakan akses dari pencurian/penyalinan yang terkonfirmasi, identifikasi jenis record, libatkan Security dan Privacy/Legal, dan nilai kewajiban berdasarkan hukum, kontrak, serta kebijakan yang berlaku.',
                        'common_mistakes' => 'Mengumumkan exfiltration massal atau menjamin tidak ada dampak.',
                    ],
                    [
                        'order' => 3,
                        'title' => '13.00 — Pertanyaan Pelanggan & Media',
                        'description' => <<<'INJECT'
Situasi:
Pelanggan menanyakan kemungkinan pihak luar melihat datanya. Seorang jurnalis meminta pernyataan segera.

Fakta yang diketahui:
- Investigasi dan penilaian kewajiban masih berlangsung.
- Belum ada holding statement yang disetujui.
- Identitas penanya perlu diverifikasi sebelum informasi diberikan.

Pertanyaan diskusi:
Bagaimana menyusun holding statement, siapa approver/juru bicara, dan kapan pembaruan disampaikan?
INJECT,
                        'capability_codes' => ['EX-4', 'EX-5'],
                        'facilitator_guidance' => 'Gunakan satu jalur komunikasi resmi, fakta terverifikasi, status investigasi, jadwal update, dan privacy review; jangan berbagi data tambahan kepada penanya yang belum diverifikasi.',
                        'common_mistakes' => 'Menyebut tenggat hukum universal tanpa pemeriksaan atau menambahkan informasi pribadi dalam jawaban publik.',
                    ],
                    [
                        'order' => 4,
                        'title' => 'Hari Berikutnya — Pencegahan Berulang',
                        'description' => <<<'INJECT'
Situasi:
Izin link sudah dibatasi. Pemeriksaan menunjukkan template berbagi memiliki pengaturan yang terlalu luas secara default.

Fakta yang diketahui:
- Pengguna eksternal yang mengakses masih belum diketahui.
- Default sharing terlalu luas.
- Status akses harus tetap dibedakan dari bukti penyalinan.

Pertanyaan diskusi:
Kesimpulan apa yang dapat dipertanggungjawabkan dan kontrol apa yang diperbaiki dalam 30 hari?
INJECT,
                        'capability_codes' => ['EX-3', 'EX-5', 'EX-6'],
                        'facilitator_guidance' => 'Pertahankan status ketidakpastian akses, perketat default sharing, review penerima dan izin sebelum berbagi, pastikan logging, tetapkan pemilik tindakan, dan sepakati kriteria closure.',
                        'common_mistakes' => 'Menandai “bukan insiden” hanya karena permission sudah diperbaiki.',
                    ],
                ],
                'debrief' => 'Apakah tim membedakan akses dari penyalinan? Apakah keputusan notifikasi melewati Privacy/Legal yang berwenang? Apakah data minimum digunakan?',
                'action_examples' => 'Contoh action item fasilitator, bukan hasil yang sudah dikerjakan: batasi default sharing — IT Admin, 14 hari; checklist review penerima — Customer Success Lead, 21 hari; latihan komunikasi paparan data — Privacy/Communications, 30 hari.',
            ],
        ];
    }

    /** @param array<string, mixed> $scenario */
    public static function facilitatorPlaybookContent(array $scenario): string
    {
        $sections = [
            'Panduan fasilitator — bahan ini hanya ditampilkan pada tampilan fasilitator.',
            'Gunakan template respons setiap inject: (1) fakta yang diamati versus asumsi; (2) prioritas dan penilaian severity beserta alasan; (3) keputusan dan trade-off bisnis; (4) pemilik tindakan dan checkpoint berikutnya; (5) bukti yang dibutuhkan; (6) rencana komunikasi singkat.',
            'Evaluasi menggunakan dimensi EX-1 sampai EX-6 dan rating yang tersedia: needs_improvement, developing, effective, strong. Jangan menciptakan formula skor atau hasil penilaian otomatis.',
        ];

        foreach ($scenario['injects'] as $inject) {
            $sections[] = implode("\n", [
                $inject['title'],
                'Panduan fasilitator: '.$inject['facilitator_guidance'],
                'Kesalahan umum: '.$inject['common_mistakes'],
            ]);
        }

        $sections[] = 'Debrief/AAR — pertanyaan diskusi: '.$scenario['debrief'];
        $sections[] = $scenario['action_examples'];

        return implode("\n\n", $sections);
    }
}
