<?php

namespace Database\Seeders\Data;

final class PortfolioCourseContent
{
    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            self::phishing(),
            self::ransomware(),
            self::dataProtection(),
        ];
    }

    /** @return array<string, mixed> */
    private static function phishing(): array
    {
        return [
            'key' => 'C-01',
            'title' => 'Kenali Phishing & Business Email Compromise (BEC)',
            'description' => 'Pelajari cara mengenali BEC dan phishing, memverifikasi permintaan berisiko melalui kanal tepercaya, serta melaporkan insiden dengan fakta yang berguna.',
            'learning_objectives' => [
                'Mengenali alamat pengirim, Reply-To, tujuan tautan, tekanan waktu, serta permintaan kredensial atau perubahan pembayaran yang mencurigakan.',
                'Memverifikasi permintaan tidak biasa lewat kanal yang sebelumnya tepercaya dan kontrol persetujuan resmi.',
                'Melaporkan interaksi mencurigakan dengan fakta yang berguna tanpa menyebarkan tautan berbahaya atau rahasia.',
            ],
            'estimated_duration_minutes' => 20,
            'module_title' => 'Phishing, BEC, dan Verifikasi Permintaan',
            'module_description' => 'Dari mengenali indikator hingga melaporkan insiden pembayaran dan autentikasi secara aman.',
            'topic' => ['code' => 'phishing-bec', 'name' => 'Phishing & Business Email Compromise'],
            'audience' => ['code' => 'finance-hr-procurement', 'name' => 'Finance, HR, Procurement & All Employees'],
            'articles' => [
                [
                    'title' => 'Modus BEC: ketika pesan terlihat sah',
                    'content_html' => <<<'HTML'
<h2>Apa itu BEC?</h2>
<p>Business Email Compromise (BEC) memanfaatkan kepercayaan dalam proses kerja sehari-hari. Pelaku dapat menyamar sebagai atasan, pemasok, pengelola keuangan, atau Help Desk. Tujuannya bisa berupa perubahan rekening pembayaran, transfer tanpa izin, pengungkapan dokumen rahasia, atau pengambilalihan akun. Nama tampilan, logo perusahaan, tata bahasa yang rapi, dan riwayat percakapan yang terlihat wajar <strong>bukan bukti identitas yang memadai</strong>. Pesan penipuan modern tidak selalu mengandung salah eja.</p>
<h3>Indikator yang perlu diperiksa</h3>
<p>Bandingkan alamat pengirim lengkap dengan domain resmi yang diketahui; perhatikan <code>Reply-To</code>; periksa tujuan tautan sebenarnya; dan nilai apakah tindakan yang diminta masuk akal untuk peran, waktu, serta prosedur organisasi. <code>portal.nusantara.example</code> berbeda dari <code>portal-nusantara.example</code>. Domain yang mirip tetapi tidak sama harus diverifikasi, apalagi jika disertai perubahan rekening, permintaan kode OTP, atau persetujuan MFA yang tidak dipicu pengguna.</p>
<h3>Jangan terjebak aturan sederhana</h3>
<p>Tidak semua email mendesak merupakan phishing, dan tidak semua email dari alamat yang dikenal aman: akun sah pun dapat diambil alih. Pengambilan keputusan yang matang didasarkan pada verifikasi independen dan kontrol proses, bukan menebak dari tampilan pesan.</p>
<h3>Studi situasi</h3>
<p>Sebuah email berlabel “Direktur Keuangan — Mendesak” meminta perubahan rekening vendor sebelum pukul 11.00. Pesan menyertakan nomor invoice, tanda tangan perusahaan, dan PDF yang tampak resmi. Karena instruksi mengubah penerima dana, Finance harus menunda <strong>perubahan tersebut</strong>, lalu menghubungi kontak pemasok yang sebelumnya tercatat dalam master data. Transaksi lain yang tidak terdampak tidak perlu otomatis dihentikan.</p>
<p><strong>Ringkasan:</strong> Perubahan rekening, akses, dan permintaan rahasia autentikasi adalah tindakan berisiko tinggi yang perlu konfirmasi terpisah.</p>
HTML,
                ],
                [
                    'title' => 'Prosedur STOP → VERIFY → APPROVE',
                    'content_html' => <<<'HTML'
<h2>STOP — tahan tindakan berisiko</h2>
<p>Jangan membuka tautan login yang tidak terverifikasi, mengunduh lampiran tak terduga, membagikan OTP, atau memproses perubahan pembayaran hanya karena ada tekanan waktu. Tentukan transaksi mana yang perlu ditahan agar kegiatan lain tetap dapat berjalan secara sah.</p>
<h2>VERIFY — pastikan lewat kanal tepercaya</h2>
<p>Mulai percakapan baru melalui nomor telepon yang sudah tercatat, portal resmi, identitas enterprise chat yang telah diketahui, atau daftar kontak pemasok di master data. Jangan menggunakan nomor telepon atau alamat balasan yang baru diberikan dalam pesan mencurigakan. Pastikan <strong>siapa</strong> yang meminta, <strong>apa</strong> yang berubah, <strong>mengapa sekarang</strong>, dan <strong>persetujuan formal</strong> apa yang dibutuhkan. Membalas thread yang sama bukan verifikasi independen.</p>
<h2>APPROVE — jalankan kontrol otorisasi</h2>
<p>Ikuti dual approval atau segregation of duties untuk pembayaran, perubahan rekening, dan pemberian akses penting. Catat hasilnya melalui workflow resmi. Jika memang mendesak, lakukan eskalasi kepada approver yang sah; urgensi tidak menghapus kontrol. Jangan memberikan password, OTP, recovery code, atau tautan sesi kepada siapa pun.</p>
<h3>Latihan keputusan</h3>
<p>Sebuah email meminta Anda membuka tautan untuk menyetujui invoice. Pilihan aman adalah membuka portal perusahaan lewat bookmark yang sudah tepercaya atau mengetik alamat yang sudah diketahui, lalu memeriksa permintaan dalam workflow resmi. Ikon gembok dan awalan HTTPS saja tidak membuktikan bahwa pihak yang meminta adalah pemasok asli.</p>
<p><strong>Ringkasan:</strong> Verifikasi adalah kontrol bisnis yang dapat ditelusuri, bukan perasaan bahwa pengirim tampak meyakinkan.</p>
HTML,
                ],
                [
                    'title' => 'Pelaporan tanpa memperluas insiden',
                    'content_html' => <<<'HTML'
<h2>Kapan melapor?</h2>
<p>Laporkan pesan mencurigakan meskipun belum mengklik apa pun. Jika tautan terlanjur dibuka atau kredensial terlanjur dimasukkan, sampaikan segera dan jelaskan tindakan yang benar-benar dilakukan. Ketepatan laporan membantu tim keamanan memilih containment; menyembunyikan kesalahan dapat memperbesar dampak.</p>
<h3>Fakta yang berguna</h3>
<p>Catat waktu, subjek, alamat pengirim yang terlihat, domain tujuan bila diamati secara aman, proses bisnis yang ditargetkan, apakah file/tautan dibuka, apakah OTP atau password dimasukkan, dan apakah perubahan pembayaran sudah disetujui. Gunakan tombol pelaporan atau kanal resmi Security/Service Desk. Ikuti kebijakan penyimpanan pesan asli; jangan meneruskan tautan atau lampiran berbahaya secara massal.</p>
<h3>Respons pertama</h3>
<p>Jika Anda memasukkan password ke halaman yang diduga palsu, hubungi tim keamanan melalui kanal tepercaya dan ikuti prosedur penggantian kredensial serta pencabutan sesi. Jika sudah ada transaksi yang diproses, segera libatkan tim pembayaran yang berwenang. Jangan melakukan investigasi jaringan, mencoba mengakses akun pihak lain, atau menghapus bukti secara mandiri tanpa instruksi incident responder.</p>
<h3>Contoh laporan yang baik</h3>
<p>“10.42 WIB, saya menerima permintaan perubahan rekening untuk invoice INV-2048 dengan alamat balasan yang tidak dikenal. Saya belum menyetujui pembayaran atau membuka lampiran. Mohon bantu verifikasi pengirim; pesan asli masih tersedia.” Laporan ini lebih berguna daripada kalimat tidak spesifik seperti “Akun saya sudah diretas” tanpa bukti.</p>
<p><strong>Checklist:</strong> Verifikasi secara independen; jangan bagikan rahasia; catat fakta; lapor secepatnya; ikuti arahan incident owner.</p>
HTML,
                ],
            ],
            'pretest' => [
                ['question' => 'Email dengan nama tampilan “Direktur Keuangan” meminta perubahan rekening vendor hari ini. Apa indikator paling kuat yang mengharuskan verifikasi tambahan?', 'options' => ['Email menggunakan tanda tangan perusahaan.', 'Instruksi mengubah rekening penerima pembayaran.', 'Bahasa pesan rapi.', 'Dikirim pada jam kantor.'], 'correct_index' => 1, 'explanation' => 'Mengubah tujuan pembayaran adalah transaksi berisiko tinggi, sekalipun pesan tampak sah.'],
                ['question' => 'Teks tautan menunjukkan https://portal.nusantara.example, tetapi tujuan sebenarnya https://portal-nusantara.example. Apa yang benar?', 'options' => ['Keduanya domain yang sama.', 'Tujuan tautan otomatis aman karena HTTPS.', 'Host berbeda; jangan gunakan sebelum diverifikasi.', 'Aman jika logo cocok.'], 'correct_index' => 2, 'explanation' => 'Titik dan tanda hubung menghasilkan hostname berbeda; HTTPS bukan bukti identitas pengirim.'],
                ['question' => 'Vendor meminta perubahan rekening melalui email. Langkah verifikasi terbaik?', 'options' => ['Balas email tersebut.', 'Gunakan nomor yang tertulis di email.', 'Hubungi nomor vendor dari master data yang sudah tepercaya.', 'Minta vendor mengirim ulang dengan huruf kapital.'], 'correct_index' => 2, 'explanation' => 'Kanal alternatif harus berasal dari sumber sebelumnya yang dipercaya.'],
                ['question' => 'Anda menerima notifikasi MFA yang tidak Anda mulai. Apa tindakan tepat?', 'options' => ['Setujui agar notifikasi berhenti.', 'Tolak dan laporkan melalui kanal resmi.', 'Bagikan kode ke Help Desk melalui chat tak dikenal.', 'Nonaktifkan MFA sendiri.'], 'correct_index' => 1, 'explanation' => 'MFA prompt tak diminta dapat menunjukkan percobaan masuk tidak sah.'],
                ['question' => 'Anda menemukan email mencurigakan tanpa membuka lampirannya. Apa tindakan terbaik?', 'options' => ['Sebarkan lampiran ke rekan untuk meminta pendapat.', 'Abaikan karena belum diklik.', 'Laporkan melalui kanal resmi beserta detail yang relevan.', 'Hapus seluruh jejak aktivitas.'], 'correct_index' => 2, 'explanation' => 'Pelaporan dini memberi kesempatan verifikasi dan perlindungan tim.'],
                ['question' => 'Anda sudah memasukkan password ke halaman yang kemudian dicurigai palsu. Respons pertama?', 'options' => ['Tunggu sampai akun terkunci.', 'Hapus riwayat browser dan diam.', 'Segera laporkan dan ikuti prosedur pengamanan akun.', 'Kirim kata sandi ke semua anggota tim.'], 'correct_index' => 2, 'explanation' => 'Tim berwenang dapat memandu reset, pencabutan sesi, dan investigasi.'],
            ],
            'posttest' => [
                ['question' => 'Anda menerima email dari billing@vendor-pay.example yang meminta persetujuan invoice, sedangkan vendor terdaftar menggunakan vendor.example. Tidak ada perubahan yang diumumkan. Apa penilaian awal terbaik?', 'options' => ['Domain berbeda memerlukan verifikasi melalui kontak vendor yang tepercaya.', 'Aman karena invoice menyertakan nomor PO.', 'Aman selama pesan berbahasa Indonesia.', 'Langsung blokir vendor permanen.'], 'correct_index' => 0, 'explanation' => 'Perubahan domain perlu konfirmasi; jangan langsung menyimpulkan atau memproses pembayaran.'],
                ['question' => 'Manajer yang biasa menyetujui transaksi sedang tidak dapat dihubungi; pesan meminta transfer mendesak di luar alur dual approval. Apa keputusan Anda?', 'options' => ['Transfer dahulu, dokumentasi nanti.', 'Pakai akun pribadi untuk transfer.', 'Eskalasi melalui jalur persetujuan alternatif yang sah tanpa melewati kontrol.', 'Minta kode OTP manajer.'], 'correct_index' => 2, 'explanation' => 'Urgensi tidak menghapus kebutuhan otorisasi.'],
                ['question' => 'Sebuah email mencurigakan tidak memiliki kesalahan tata bahasa dan memakai logo asli. Fakta apa yang benar?', 'options' => ['Grammar bagus membuktikan identitas.', 'Logo dapat dipalsukan; perilaku dan sumber harus diverifikasi.', 'Email sah jika subjeknya familiar.', 'Email sah jika ada lampiran PDF.'], 'correct_index' => 1, 'explanation' => 'Penyerang dapat meniru gaya komunikasi perusahaan.'],
                ['question' => 'Rekan kerja melaporkan telah membuka tautan phishing tetapi belum mengisi data. Informasi paling berguna dalam laporan?', 'options' => ['Mengklaim “semua data sudah dicuri”.', 'Waktu, domain, aksi yang dilakukan, perangkat, dan fakta yang belum diketahui.', 'Tidak perlu laporan.', 'Hanya menuliskan warna tombol.'], 'correct_index' => 1, 'explanation' => 'Bukti faktual memungkinkan triage tanpa asumsi berlebihan.'],
                ['question' => 'Permintaan perubahan rekening datang melalui rangkaian email lama vendor yang tampak asli. Apa langkah paling tepat?', 'options' => ['Setujui karena ada riwayat thread.', 'Lakukan verifikasi independen dan kontrol persetujuan karena akun vendor bisa dikompromikan.', 'Minta tanda tangan digital dalam email yang sama saja.', 'Abaikan seluruh pesan selamanya.'], 'correct_index' => 1, 'explanation' => 'Akun dan thread sah pun dapat disalahgunakan.'],
                ['question' => 'Setelah melaporkan pesan, apa yang tidak seharusnya Anda lakukan?', 'options' => ['Mengikuti arahan tim keamanan.', 'Menjaga bukti sesuai prosedur.', 'Mem-forward tautan dan lampiran mencurigakan ke seluruh divisi.', 'Mencatat nomor tiket insiden.'], 'correct_index' => 2, 'explanation' => 'Penyebaran ulang meningkatkan paparan.'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function ransomware(): array
    {
        return [
            'key' => 'C-02',
            'title' => 'Ransomware: Pengenalan, Respons Awal & Pemulihan Aman',
            'description' => 'Kenali indikator ransomware, pilih langkah eskalasi dan containment yang sah, serta pahami prasyarat pemulihan yang aman.',
            'learning_objectives' => [
                'Mengenali indikator ransomware dan membedakan gejala dengan insiden yang sudah dikonfirmasi.',
                'Memilih langkah pelaporan dan containment awal yang sah untuk mengurangi penyebaran dan menjaga bukti.',
                'Menjelaskan perlunya backup tepercaya, pemeriksaan integritas, pemulihan bertahap, dan incident ownership.',
            ],
            'estimated_duration_minutes' => 20,
            'module_title' => 'Ransomware: Respons dan Recovery',
            'module_description' => 'Awareness organisasi tentang deteksi, respons awal, kesinambungan bisnis, dan recovery.',
            'topic' => ['code' => 'ransomware-response', 'name' => 'Ransomware Response'],
            'audience' => ['code' => 'all-employees-it-leads', 'name' => 'All Employees & IT Collaborators'],
            'articles' => [
                [
                    'title' => 'Ancaman ransomware terhadap operasi bisnis',
                    'content_html' => <<<'HTML'
<h2>Apa yang terjadi saat ransomware menyerang?</h2>
<p>Ransomware dapat membuat berkas dan sistem tidak dapat digunakan sehingga proses bisnis terhenti. Beberapa insiden juga melibatkan pencurian data. Namun, munculnya ransom note pada satu perangkat belum membuktikan bahwa seluruh server telah terinfeksi atau seluruh data sudah disalin. Tim respons perlu memastikan cakupan, kronologi, dan fakta yang benar-benar tersedia.</p>
<h3>Indikator awal</h3>
<p>File mendadak tidak terbuka, ekstensi berubah tanpa sebab, muncul catatan tebusan, alert keamanan berulang, aktivitas akun tak wajar, atau perubahan mendadak pada file share dapat menjadi petunjuk. Sebaliknya, laptop yang lambat saja belum cukup untuk menyatakan ransomware. Karyawan harus mencatat gejala awal, waktu kejadian, perangkat, dan layanan bisnis yang terganggu.</p>
<h3>Dampak ke organisasi</h3>
<p>Layanan pelanggan, proses pembayaran, pemrosesan pesanan, dan akses dokumen bisa terhenti. Karena setiap unit memiliki informasi berbeda, koordinasi Security, IT, pemilik proses, dan pimpinan sangat penting. Insiden perlu ditangani sebagai masalah keamanan <strong>dan</strong> keberlangsungan operasional.</p>
<h3>Contoh</h3>
<p>Pukul 08.20 beberapa spreadsheet di folder bersama tidak dapat dibuka, sementara file baru meminta tebusan. Finance memerlukan data untuk pembayaran siang. Tindakan tepat adalah melaporkan tanda-tanda tersebut, tidak mencoba menjalankan file yang mencurigakan, menjelaskan proses bisnis yang terganggu, dan mengaktifkan kanal respons insiden.</p>
<p><strong>Ringkasan:</strong> Sampaikan gejala yang diamati dan dampak bisnisnya; konfirmasi teknis serta eradikasi merupakan tanggung jawab tim berwenang.</p>
HTML,
                ],
                [
                    'title' => 'Respons 15 menit pertama: aman dan berwenang',
                    'content_html' => <<<'HTML'
<h2>1. Hentikan aktivitas berisiko</h2>
<p>Jangan menjalankan “decryptor” dari sumber tidak dikenal, memasang ulang sistem, membayar tebusan, atau menyalin berkas yang mencurigakan ke laptop/USB pribadi. Hindari mengirim artefak berbahaya melalui email pribadi atau chat umum.</p>
<h2>2. Ikuti prosedur isolasi yang disetujui</h2>
<p>Dalam banyak situasi, isolasi perangkat terdampak dari jaringan dapat menahan penyebaran. Namun, langkah tepat—memutus Wi-Fi, kabel jaringan, atau memakai fitur isolasi endpoint—harus mengikuti playbook dan arahan tim Security/IT. Jangan secara serampangan mematikan server produksi: tindakan itu bisa mengganggu layanan dan menghilangkan bukti sementara yang penting.</p>
<h2>3. Laporkan melalui kanal yang masih aman</h2>
<p>Jika email atau chat kantor diduga terdampak, gunakan jalur cadangan yang disetujui. Sampaikan identitas perangkat, gejala, waktu, layanan terdampak, serta tindakan yang sudah dilakukan. Jangan menjanjikan estimasi pemulihan tanpa persetujuan incident owner.</p>
<h2>4. Pertahankan informasi</h2>
<p>Catat folder atau aplikasi yang terdampak, pesan yang terlihat, serta pemilik proses bisnis. Tangkapan layar dapat membantu apabila bisa diperoleh tanpa membuka file yang berbahaya. Catat fakta, bukan dugaan.</p>
<h3>Latihan keputusan</h3>
<p>Rekan kerja menawarkan menguji file yang terindikasi terenkripsi pada laptop pribadi. Tolak tindakan tersebut karena dapat memperluas risiko; serahkan pemeriksaan kepada responder yang memiliki lingkungan dan otorisasi sesuai prosedur.</p>
<p><strong>Ringkasan:</strong> Respons dini yang baik mengutamakan eskalasi, isolasi terkendali, dan observasi yang dapat dipercaya.</p>
HTML,
                ],
                [
                    'title' => 'Pemulihan, backup, dan komunikasi',
                    'content_html' => <<<'HTML'
<h2>Recovery bukan sekadar menekan tombol restore</h2>
<p>Sebelum pemulihan, incident owner harus memiliki dasar yang cukup bahwa jalur kompromi sudah dikendalikan, backup dapat dipercaya, dan sistem hasil restore tidak akan langsung terinfeksi kembali. Integritas dan waktu backup perlu diverifikasi. Pemulihan sebaiknya bertahap berdasarkan layanan bisnis yang paling penting.</p>
<h3>Business continuity</h3>
<p>Proses manual sementara yang disetujui dapat mempertahankan layanan pelanggan atau pencatatan pesanan. Namun, setiap transaksi dan pengecualian perlu dicatat agar dapat direkonsiliasi ketika sistem pulih. Tanpa kontrol, solusi sementara justru dapat menimbulkan kesalahan transaksi atau pengungkapan data.</p>
<h3>Komunikasi berbasis fakta</h3>
<p>Jelaskan layanan apa yang terganggu, informasi yang belum terverifikasi, jalur kerja sementara, dan waktu pembaruan berikutnya. Pembayaran tebusan tidak menjamin dekripsi atau penghapusan data oleh pelaku. Keputusan hukum, asuransi, negosiasi, dan notifikasi eksternal harus berada pada pemangku kepentingan yang diberi wewenang, bukan karyawan secara individual.</p>
<h3>Menutup insiden secara benar</h3>
<p>Akses sudah kembali belum berarti seluruh masalah selesai. Verifikasi proses kritis, rekonsiliasi pekerjaan manual, pemantauan tambahan, serta dokumentasi risiko tersisa tetap dibutuhkan. Setelah itu, tetapkan pemilik dan tenggat tindakan perbaikan yang jelas.</p>
<p><strong>Checklist:</strong> Eskalasi cepat, isolasi sesuai otorisasi, lindungi bukti, periksa backup, pulihkan bertahap, dan komunikasikan fakta yang sudah diverifikasi.</p>
HTML,
                ],
            ],
            'pretest' => [
                ['question' => 'Banyak file mendadak tidak bisa dibuka dan muncul pesan meminta tebusan. Pernyataan paling tepat?', 'options' => ['Semua server pasti terinfeksi.', 'Ada indikasi serius yang perlu segera dilaporkan dan ditriase.', 'Ini pasti hanya masalah printer.', 'Data pasti tidak dapat dipulihkan.'], 'correct_index' => 1, 'explanation' => 'Jangan menyimpulkan seluruh cakupan sebelum investigasi.'],
                ['question' => 'Perangkat kerja diduga terkena ransomware. Apa tindakan awal yang tepat bagi karyawan?', 'options' => ['Unduh alat pemulihan acak.', 'Salin file ke USB pribadi.', 'Laporkan dan ikuti instruksi isolasi resmi.', 'Hapus semua log.'], 'correct_index' => 2, 'explanation' => 'Respons harus dikoordinasikan dengan tim berwenang.'],
                ['question' => 'Anda diminta mematikan server produksi agar “aman” tanpa konfirmasi incident owner. Apa keputusan terbaik?', 'options' => ['Langsung matikan semua server.', 'Eskalasi dan ikuti prosedur isolasi yang disetujui.', 'Hapus seluruh backup.', 'Bayar tebusan dahulu.'], 'correct_index' => 1, 'explanation' => 'Tindakan berdampak tinggi harus sesuai otorisasi dan kebutuhan bukti.'],
                ['question' => 'Mengapa backup yang tersedia belum otomatis berarti sistem siap dipulihkan?', 'options' => ['Backup selalu palsu.', 'Pemulihan tetap membutuhkan verifikasi integritas, keamanan, dan prioritas layanan.', 'Backup hanya berguna untuk email.', 'Setiap insiden membutuhkan tebusan.'], 'correct_index' => 1, 'explanation' => 'Backup merupakan salah satu komponen recovery yang aman.'],
                ['question' => 'Laptop terasa lambat tanpa indikator lain. Kesimpulan yang benar?', 'options' => ['Ransomware sudah pasti terjadi.', 'Tidak mungkin ada insiden.', 'Belum cukup bukti; catat gejala dan lakukan triage sesuai prosedur.', 'Sebarkan kabar kepada pelanggan.'], 'correct_index' => 2, 'explanation' => 'Gejala tunggal tidak cukup untuk konfirmasi.'],
                ['question' => 'Siapa yang berwenang menyatakan layanan benar-benar pulih?', 'options' => ['Setiap orang yang bisa login.', 'Pengguna pertama yang file-nya terbuka.', 'Pihak yang ditunjuk dalam prosedur recovery berdasarkan kriteria dan verifikasi.', 'Pihak eksternal tanpa mandat.'], 'correct_index' => 2, 'explanation' => 'Kesiapan operasional ditentukan oleh kriteria terukur dan otoritas yang benar.'],
            ],
            'posttest' => [
                ['question' => 'Tim Customer Care melihat ransom note pada share bersama sementara email internal mengalami gangguan. Langkah paling berguna?', 'options' => ['Kirim file contoh ke akun email pribadi.', 'Gunakan kanal pelaporan alternatif yang disetujui dan catat waktu/gejala.', 'Tutup laporan sampai jam kerja selesai.', 'Unggah file ke forum umum.'], 'correct_index' => 1, 'explanation' => 'Kanal cadangan dan catatan faktual mempercepat koordinasi.'],
                ['question' => 'Dashboard keamanan menandai beberapa file terenkripsi, tetapi belum ada investigasi forensik. Apa pesan internal awal yang akurat?', 'options' => ['Semua data pelanggan pasti bocor.', 'Tidak ada masalah.', '“Kami menginvestigasi gangguan akses pada beberapa file; cakupan masih diverifikasi.”', '“Kami menjamin recovery satu jam.”'], 'correct_index' => 2, 'explanation' => 'Komunikasikan fakta, ketidakpastian, dan tindakan.'],
                ['question' => 'Rekan mengusulkan menjalankan decryptor.exe yang ditemukan lewat mesin pencari pada laptop terindikasi. Sikap yang tepat?', 'options' => ['Jalankan sebagai administrator.', 'Jangan jalankan; serahkan opsi recovery kepada tim IR sesuai prosedur.', 'Kirim ke pelanggan.', 'Ganti nama file agar dipercaya antivirus.'], 'correct_index' => 1, 'explanation' => 'Alat tak dipercaya dapat memperburuk kompromi dan merusak bukti.'],
                ['question' => 'Backup tersedia tetapi belum diuji dan tim menduga jalur masuk penyerang masih aktif. Keputusan aman?', 'options' => ['Pulihkan seluruh sistem tanpa pemeriksaan.', 'Pastikan containment, verifikasi backup, dan pulihkan layanan secara bertahap dengan pemilik yang jelas.', 'Hapus log untuk mempercepat.', 'Menyalahkan pelapor.'], 'correct_index' => 1, 'explanation' => 'Recovery bertahap menurunkan risiko reinfeksi dan gangguan berulang.'],
                ['question' => 'Saat sistem utama down, unit bisnis memakai proses manual sementara. Apa kontrol yang harus ada?', 'options' => ['Bebaskan semua persetujuan.', 'Catat transaksi dan pengecualian untuk rekonsiliasi setelah layanan pulih.', 'Simpan data pribadi di chat publik.', 'Hilangkan audit trail.'], 'correct_index' => 1, 'explanation' => 'Continuity harus tetap dapat ditelusuri dan direkonsiliasi.'],
                ['question' => 'Seorang manajer bertanya “Apakah ini pasti ransomware?” saat investigasi masih berlangsung. Jawaban terbaik?', 'options' => ['“Ya, semua sistem hilang.”', '“Tidak mungkin.”', '“Ada indikator kuat yang sedang ditriase; status dan cakupan belum dikonfirmasi.”', '“Tanyakan ke pelaku.”'], 'correct_index' => 2, 'explanation' => 'Hindari overclaim sebelum fakta terbukti.'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function dataProtection(): array
    {
        return [
            'key' => 'C-03',
            'title' => 'Perlindungan Data Pribadi & Social Engineering',
            'description' => 'Pahami minimisasi data, verifikasi identitas dan otorisasi per objek, serta eskalasi paparan secara akurat dan menjaga privasi.',
            'learning_objectives' => [
                'Mengenali informasi pribadi/rahasia, tujuan penggunaan, kebutuhan akses, dan pengungkapan yang tidak perlu.',
                'Memverifikasi identitas peminta serta otorisasi objek secara terpisah sebelum berbagi data.',
                'Melakukan eskalasi paparan data dengan fakta, containment terotorisasi, dan komunikasi yang menjaga privasi.',
            ],
            'estimated_duration_minutes' => 20,
            'module_title' => 'Perlindungan Data dan Social Engineering',
            'module_description' => 'Praktik minimisasi, verifikasi akses, pembagian aman, dan respons paparan data.',
            'topic' => ['code' => 'data-protection-social-engineering', 'name' => 'Data Protection & Social Engineering'],
            'audience' => ['code' => 'customer-facing-hr-finance', 'name' => 'Customer Service, HR, Finance & All Employees'],
            'articles' => [
                [
                    'title' => 'Data bukan sekadar dokumen',
                    'content_html' => <<<'HTML'
<h2>Apa yang perlu dilindungi?</h2>
<p>Data pribadi dapat berupa nama yang dipadukan dengan identitas unik, kontak, riwayat transaksi, catatan pegawai, atau kombinasi informasi yang memungkinkan seseorang diidentifikasi. Informasi bisnis rahasia pun perlu dijaga meskipun bukan data pribadi. Klasifikasi, konteks penggunaan, dan kebijakan organisasi menentukan tingkat perlindungannya.</p>
<h3>Tujuan dan minimisasi</h3>
<p>Sebelum menggunakan data, tanyakan: mengapa diperlukan, siapa yang berhak mengaksesnya, kolom mana yang benar-benar dibutuhkan, serta bagaimana penyimpanan dan masa retensinya diatur. Ekspor seluruh database pelanggan tidak proporsional jika tugas hanya meminta nomor pesanan dan status pengiriman. Gunakan data minimum melalui kanal resmi.</p>
<h3>Bisa membuka bukan berarti boleh menyebarkan</h3>
<p>Akses teknis terhadap suatu file tidak otomatis memberi hak untuk membagikan atau menyalinnya. Prinsip least privilege membatasi penggunaan pada kebutuhan pekerjaan yang sah. Screenshot, link berbagi, CSV, lampiran email, dan penyimpanan cloud dapat membuat salinan baru di luar sistem asal sehingga perlu perlindungan yang setara.</p>
<h3>Contoh</h3>
<p>Customer Success perlu memastikan status pengiriman satu pelanggan. Langkah yang benar adalah menggunakan record resmi yang terotorisasi dan menyampaikan informasi yang relevan kepada pelanggan yang telah diverifikasi. Mengirim database pengiriman lengkap ke email pribadi bukan jalan pintas yang aman.</p>
<p><strong>Ringkasan:</strong> Selalu nilai sensitivitas, tujuan, izin akses, kanal berbagi, dan masa retensi sebelum memproses data.</p>
HTML,
                ],
                [
                    'title' => 'Social engineering lewat identitas dan wewenang',
                    'content_html' => <<<'HTML'
<h2>Wewenang tidak dibuktikan lewat nada bicara</h2>
<p>Pelaku dapat mengaku sebagai direksi, auditor, petugas IT, atau wakil regulator. Mereka memanfaatkan tekanan, ketakutan terhadap hukuman, atau keadaan mendesak palsu. Bahkan akun karyawan yang sah dapat diambil alih; foto profil dan nama tampilan tidak membuktikan bahwa permintaan tertentu boleh dilaksanakan.</p>
<h3>Lakukan dua pemeriksaan</h3>
<p>Pertama, periksa <strong>identitas</strong>: apakah benar orang atau proses yang dimaksud? Kedua, periksa <strong>otorisasi</strong>: apakah identitas tersebut boleh menerima objek data ini untuk tujuan yang dinyatakan? Login berhasil tidak otomatis memberi izin mengakses semua data lintas divisi, pengguna, atau tenant. Jika ada tiket dan approval, validasi melalui sistem resminya—bukan sekadar screenshot dalam chat.</p>
<h3>Berbagi secara aman</h3>
<p>Utamakan pemberian akses terbatas di sistem asal. Jika perlu membuat file, gunakan penyimpanan yang disetujui, pastikan daftar penerima, sertakan kolom minimum, dan tinjau izin berbagi sebelum mengirim. Jangan menggunakan link publik atau akun pribadi hanya karena ada tenggat mendesak.</p>
<h3>Contoh</h3>
<p>Penelepon yang mengetahui nama CEO meminta seluruh data payroll “untuk audit”. Pengetahuan tentang CEO bukan bukti bahwa penelepon berwenang. Arahkan permintaan ke proses audit/HR yang telah disetujui tanpa membocorkan record saat telepon berlangsung.</p>
<p><strong>Ringkasan:</strong> Verifikasi identitas peminta, tujuan penggunaan, izin terhadap objek data, dan kanal pengiriman.</p>
HTML,
                ],
                [
                    'title' => 'Jika data salah kirim atau terbuka',
                    'content_html' => <<<'HTML'
<h2>Kenali kejadian dan segera laporkan</h2>
<p>Lampiran salah penerima, izin link terlalu terbuka, tautan unduhan publik, atau log akses tidak biasa dapat menunjukkan paparan data. Pelaporan cepat membantu tim berwenang menilai jenis data, cakupan akses, periode kejadian, dan langkah pembatasan. Jangan mengklaim data sudah dicuri—atau pasti belum dicuri—tanpa bukti.</p>
<h3>Containment sesuai kewenangan</h3>
<p>Jika memiliki izin yang benar, batasi akses berbagi yang salah atau gunakan fitur recall resmi; pertahankan log dan bukti insiden. Beri tahu tim Security/Privacy dan pemilik proses melalui jalur resmi. Jangan menghapus jejak, menekan penerima untuk melakukan tindakan di luar prosedur, atau menghubungi seluruh pelanggan sendiri tanpa instruksi incident owner.</p>
<h3>Dokumentasi penting</h3>
<p>Catat waktu, file/sumber, kategori data, penerima atau cakupan akses, pengaturan link, langkah containment, dan pertanyaan yang belum terjawab. Hindari menempelkan data pribadi lengkap ke tiket insiden; cukup referensikan lokasi aman dan kategorinya sesuai kebijakan.</p>
<h3>Komunikasi dan kewajiban hukum</h3>
<p>Aturan pemberitahuan berbeda menurut yurisdiksi, jenis data, kontrak, dan fakta insiden. Tim Privacy/Legal berwenang menilai kewajiban dan tenggat yang berlaku. Karyawan tidak boleh mengarang satu batas waktu universal atau mengumumkan bahwa terjadi kebocoran sebelum penilaian yang sah.</p>
<h3>Contoh</h3>
<p>Daftar pelanggan sempat berada pada link publik selama 25 menit. Responder perlu mencatat pengaturan link, membatasi akses secara sah, menyimpan log, dan melaporkan kejadian. Tanpa bukti, tidak benar menyatakan “tidak ada yang mengunduh” hanya karena belum ada komplain.</p>
<p><strong>Checklist:</strong> Klasifikasikan, minimalkan, verifikasi identitas dan izin, gunakan kanal terbatas, laporkan paparan, simpan fakta.</p>
HTML,
                ],
            ],
            'pretest' => [
                ['question' => 'Tim layanan pelanggan membutuhkan status satu pesanan. Dataset apa yang paling sesuai?', 'options' => ['Seluruh database pelanggan.', 'Hanya data pesanan yang relevan melalui akses yang diizinkan.', 'Semua nomor identitas karyawan.', 'Arsip penggajian.'], 'correct_index' => 1, 'explanation' => 'Gunakan data minimum sesuai tujuan dan izin.'],
                ['question' => 'Seorang penelepon menyebut nama CEO dan meminta daftar gaji. Apakah permintaan otomatis sah?', 'options' => ['Ya, karena mengetahui nama CEO.', 'Ya, karena mendesak.', 'Tidak; verifikasi identitas dan otorisasi melalui proses resmi.', 'Ya, jika suaranya percaya diri.'], 'correct_index' => 2, 'explanation' => 'Identitas dan izin akses adalah pemeriksaan berbeda.'],
                ['question' => 'Anda bisa mengakses file HR secara teknis. Apa artinya?', 'options' => ['Boleh membagikan kepada semua teman.', 'Hak akses teknis tidak otomatis mengizinkan penggunaan di luar tujuan kerja.', 'File pasti bukan rahasia.', 'Seluruh data menjadi milik pribadi.'], 'correct_index' => 1, 'explanation' => 'Least privilege dan purpose limitation tetap berlaku.'],
                ['question' => 'File pelanggan terkirim ke penerima yang salah. Apa langkah awal?', 'options' => ['Abaikan bila belum ada komplain.', 'Unggah file ke media sosial agar transparan.', 'Segera laporkan, lakukan containment yang diotorisasi, dan catat fakta.', 'Hapus semua log.'], 'correct_index' => 2, 'explanation' => 'Respons yang cepat dan terlacak membantu penilaian dampak.'],
                ['question' => 'Link berbagi dokumen berstatus “Anyone with the link”, padahal hanya dua anggota tim memerlukan akses. Apa tindakan tepat?', 'options' => ['Biarkan saja.', 'Gunakan akses terbatas untuk dua penerima sesuai persetujuan.', 'Kirim ke grup umum.', 'Bagikan lewat akun pribadi.'], 'correct_index' => 1, 'explanation' => 'Batasi cakupan akses sesuai kebutuhan.'],
                ['question' => 'Siapa yang menentukan apakah pemberitahuan hukum tentang insiden data harus dikirim?', 'options' => ['Siapa pun yang membaca rumor.', 'Tim berwenang berdasarkan fakta, kontrak, hukum, dan kebijakan.', 'Semua karyawan secara independen.', 'Pemilik chat grup.'], 'correct_index' => 1, 'explanation' => 'Kewajiban harus dinilai menurut konteks yang berlaku.'],
            ],
            'posttest' => [
                ['question' => 'Tim pemasaran meminta CSV seluruh pelanggan untuk satu kampanye yang hanya menyasar pelanggan yang opt-in. Apa tindakan paling tepat?', 'options' => ['Ekspor seluruh tabel termasuk kolom yang tidak dibutuhkan.', 'Gunakan daftar penerima yang terotorisasi dan hanya atribut yang diperlukan.', 'Bagikan tautan publik.', 'Kirim dahulu ke akun pribadi.'], 'correct_index' => 1, 'explanation' => 'Kebutuhan bisnis harus ditopang minimisasi dan persetujuan yang sesuai.'],
                ['question' => 'Pesan chat dari akun yang mengaku auditor meminta data penggajian lengkap tanpa tiket. Apa respons terbaik?', 'options' => ['Kirim jika menggunakan foto profil kantor.', 'Verifikasi identitas dan dasar otorisasi lewat kanal dan workflow audit resmi.', 'Kirim sebagian nomor identitas untuk percobaan.', 'Abaikan seluruh audit yang sah.'], 'correct_index' => 1, 'explanation' => 'Validasi requestor, tujuan, dan izin objek sebelum berbagi.'],
                ['question' => 'Link laporan internal tidak sengaja dapat diakses publik selama 20 menit. Mana laporan awal yang faktual?', 'options' => ['“Tidak ada yang melihatnya” tanpa log.', '“Seluruh pelanggan pasti terdampak”.', '“Akses publik terdeteksi 14:10–14:30; akses kini dibatasi; cakupan sedang diperiksa.”', '“Ini bukan insiden karena tidak ada komplain.”'], 'correct_index' => 2, 'explanation' => 'Pisahkan apa yang diketahui dari apa yang belum diverifikasi.'],
                ['question' => 'Anda memerlukan bukti bahwa pesanan dikirim. Data mana yang proporsional?', 'options' => ['Nomor pesanan dan status pengiriman yang memang boleh diakses.', 'Riwayat kesehatan pelanggan.', 'Semua dokumen identitas semua pengguna.', 'Seluruh data bank.'], 'correct_index' => 0, 'explanation' => 'Hanya data relevan untuk tujuan saat itu.'],
                ['question' => 'Seorang kolega benar-benar pegawai HR, tetapi meminta file pelanggan yang bukan bagian pekerjaannya. Apa yang perlu dipastikan?', 'options' => ['Hanya bahwa ia pegawai.', 'Bahwa permintaan dan objek yang diminta diizinkan untuk tugasnya.', 'Bahwa chat memakai emoji kantor.', 'Bahwa ia menyebut kode tim.'], 'correct_index' => 1, 'explanation' => 'Keaslian identitas bukan izin otomatis atas setiap data.'],
                ['question' => 'Setelah salah kirim dokumen, kolega menyarankan menghapus tiket agar tidak terlihat. Apa respons yang aman?', 'options' => ['Hapus jejak audit.', 'Catat kejadian, ikuti arahan incident owner, dan simpan bukti sesuai kebijakan.', 'Kirim ulang ke lebih banyak penerima.', 'Umumkan hasil investigasi yang belum ada.'], 'correct_index' => 1, 'explanation' => 'Integritas pelaporan dan evidence penting untuk penanganan yang benar.'],
            ],
        ];
    }
}
