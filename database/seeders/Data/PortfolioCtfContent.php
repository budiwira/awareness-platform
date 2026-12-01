<?php

namespace Database\Seeders\Data;

final class PortfolioCtfContent
{
    /**
     * @param  array{idor: string, spraying: string, bec: string}  $flags
     * @return list<array<string, mixed>>
     */
    public static function all(array $flags): array
    {
        return [
            [
                'title' => 'CTF-01 — IDOR: Akses Invoice di Luar Kepemilikan',
                'description' => <<<'PROMPT'
Tim QA menemukan hasil uji baca dokumen pada portal invoice sintetis. Akun finance-a seharusnya hanya dapat membaca invoice yang dimilikinya. Dari bukti di bawah, identifikasi nomor invoice yang seharusnya ditolak tetapi justru dikembalikan oleh server. Masukkan jawaban dengan format SECURAWARE{nomor_invoice}. Gunakan hanya artefak ini; tidak perlu mencoba endpoint lain.

Synthetic artifact:
Authenticated principal: finance-a
Tenant: nusantara
Authorized invoice list from server-side access matrix:
  INV-1041 -> owner finance-a -> authorized
  INV-1043 -> owner finance-a -> authorized
  INV-1042 -> owner finance-b -> NOT authorized for finance-a

HTTP observations (test fixture, not live server):
  10:12:05 GET /api/invoices/INV-1041 | principal=finance-a | HTTP 200
  10:12:11 GET /api/invoices/INV-1042 | principal=finance-a | HTTP 200
  10:12:17 GET /api/invoices/INV-1043 | principal=finance-a | HTTP 200
PROMPT,
                'category' => 'web_security',
                'difficulty' => 'beginner',
                'points' => 100,
                'flag' => $flags['idor'],
                'hints' => [
                    [
                        'position' => 1,
                        'title' => 'Autentikasi dan otorisasi objek',
                        'body_html' => '<p>Autentikasi pengguna berbeda dari izin membaca setiap objek. Bandingkan pemilik invoice dengan principal pemanggil.</p>',
                        'unlock_after_incorrect_attempts' => 1,
                    ],
                    [
                        'position' => 2,
                        'title' => 'Bandingkan matriks dan respons',
                        'body_html' => '<p>Perhatikan baris <code>HTTP 200</code> yang bertentangan dengan matriks otorisasi objek.</p>',
                        'unlock_after_incorrect_attempts' => 2,
                    ],
                ],
                'review' => [
                    'solution_explanation_html' => '<p>INV-1042 milik pengguna lain dikembalikan kepada finance-a meskipun matriks akses menyatakan bahwa invoice itu tidak diizinkan. Jawaban mengidentifikasi nomor objek yang ditolak secara tidak benar.</p>',
                    'security_concept_html' => '<p>Ini adalah masalah otorisasi tingkat objek (IDOR/BOLA). Menyembunyikan invoice pada frontend tidak cukup; server harus memastikan pengguna yang telah login memang berhak atas setiap objek invoice. Berada di tenant yang sama tidak membuktikan kepemilikan user.</p>',
                    'common_mistakes_html' => '<ul><li>Menganggap setiap akun login boleh membaca seluruh invoice dalam tenant.</li><li>Menggunakan nomor invoice yang sulit ditebak sebagai pengganti otorisasi.</li><li>Menganggap HTTP 200 aman karena link disembunyikan UI.</li></ul>',
                    'remediation_html' => '<p>Terapkan pemeriksaan otorisasi per objek dalam controller, service, atau policy; gunakan deny-by-default; validasi tenant serta kepemilikan atau ruang lingkup akses; catat penolakan secara tepat; dan uji akses user A ke objek user B maupun lintas tenant. Tidak perlu kode eksploitasi atau data nyata.</p>',
                ],
            ],
            [
                'title' => 'CTF-02 — SOC Log Analysis: Password Spraying Tersembunyi',
                'description' => <<<'PROMPT'
SOC menerima potongan log autentikasi sintetis. Satu sumber mencoba kata sandi pada beberapa akun, kemudian memperoleh login berhasil. Tentukan akun yang perlu diprioritaskan untuk investigasi setelah pola password spraying. Jawab dengan format SECURAWARE{namaakun_password_spraying}. Akses berhasil belum membuktikan pencurian data; buat kesimpulan sesuai bukti yang tersedia.

Synthetic artifact (IPs are documentation-only ranges):
Timestamp  Account   Source IP       Event              MFA outcome
09:10:01   dina      198.51.100.24   password_failed    not_reached
09:10:13   rafi      198.51.100.24   password_failed    not_reached
09:10:27   naya      198.51.100.24   password_failed    not_reached
09:10:42   arya      203.0.113.18    login_success      approved
09:11:05   bayu      198.51.100.24   password_failed    not_reached
09:11:16   naya      198.51.100.24   login_success      bypassed_by_policy
09:11:21   dina      203.0.113.18    login_success      approved
09:12:10   rafi      198.51.100.24   password_failed    not_reached
PROMPT,
                'category' => 'log_analysis',
                'difficulty' => 'intermediate',
                'points' => 200,
                'flag' => $flags['spraying'],
                'hints' => [
                    [
                        'position' => 1,
                        'title' => 'Korelasi berdasarkan sumber',
                        'body_html' => '<p>Kelompokkan kegagalan berdasarkan <code>Source IP</code>, bukan hanya berdasarkan username atau total kegagalan satu akun.</p>',
                        'unlock_after_incorrect_attempts' => 1,
                    ],
                    [
                        'position' => 2,
                        'title' => 'Cari login setelah kegagalan',
                        'body_html' => '<p>Cari keberhasilan sesudah beberapa kegagalan dari sumber yang sama; jangan mencampurnya dengan keberhasilan dari sumber berbeda.</p>',
                        'unlock_after_incorrect_attempts' => 2,
                    ],
                ],
                'review' => [
                    'solution_explanation_html' => '<p>Sumber 198.51.100.24 menghasilkan kegagalan autentikasi di beberapa akun, lalu berhasil login ke naya dengan hasil kebijakan MFA yang perlu diperiksa. Pola ini konsisten dengan dugaan password spraying, sehingga naya perlu diprioritaskan untuk verifikasi identitas, audit sesi, dan keputusan containment. Log tersebut belum membuktikan adanya unduhan file atau exfiltration.</p>',
                    'security_concept_html' => '<p>Password spraying menggunakan sedikit tebakan pada banyak akun. Korelasikan waktu, sumber, hasil autentikasi, dan MFA; bedakan indikator yang konsisten dengan serangan dari bukti dampak yang belum tersedia.</p>',
                    'common_mistakes_html' => '<ul><li>Menyebut satu salah ketik password sebagai spraying.</li><li>Menggabungkan login dari IP yang berbeda tanpa korelasi.</li><li>Menyimpulkan pencurian data hanya dari satu login berhasil.</li></ul>',
                    'remediation_html' => '<p>Tinjau konteks login dan token sesi, gunakan MFA yang tahan phishing jika sesuai, korelasikan deteksi lintas akun/IP, audit pengecualian kebijakan akses, lakukan containment kredensial/sesi secara terotorisasi, dan bedakan fakta dari hal yang belum diketahui.</p>',
                ],
            ],
            [
                'title' => 'CTF-03 — Investigasi Email BEC: Tujuan Tautan Palsu',
                'description' => <<<'PROMPT'
Tim Finance menerima email berikut dalam latihan yang sepenuhnya sintetis. Tentukan hostname tujuan tautan login yang tidak sama dengan portal organisasi tepercaya. Masukkan format SECURAWARE{hostname} (tanpa protokol dan tanpa path). Domain dan alamat dalam latihan menggunakan namespace .example; jangan membuka tautan atau menghubungi pengirim.

Synthetic artifact:
Official Finance portal (pre-registered): finance.nusantara.example
Approved supplier contact:            invoices@vendor.example

From:       "Finance Operations" <payments@vendor-pay.example>
Reply-To:   approvals@vendor-pay.example
To:         finance@nusantara.demo.example
Subject:    Tindakan segera — perubahan rekening INV-2048
Date:       Tue, 01 Dec 2026 09:16 +0700

Body:
  Kami telah memperbarui rekening penerima. Agar invoice tidak ditunda,
  login dan konfirmasi sebelum pukul 10:00. Jika gagal, kirim kode OTP.

Displayed anchor text:
  hxxps://finance.nusantara.example/approve/INV-2048
Actual link destination (defanged):
  hxxps://finance-nusantara-login.example/session/INV-2048
Attachment mentioned:
  Payment_Update.html (text label only; no executable attachment)
PROMPT,
                'category' => 'phishing',
                'difficulty' => 'advanced',
                'points' => 350,
                'flag' => $flags['bec'],
                'hints' => [
                    [
                        'position' => 1,
                        'title' => 'Bandingkan tujuan tautan',
                        'body_html' => '<p>Nama tampilan, subjek invoice, dan teks tautan yang terlihat bisa direkayasa. Bandingkan <em>actual link destination</em> dengan domain portal yang telah diketahui.</p>',
                        'unlock_after_incorrect_attempts' => 1,
                    ],
                    [
                        'position' => 2,
                        'title' => 'Ambil hostname',
                        'body_html' => '<p>Ambil hostname tujuan saja, bukan alamat pengirim atau keseluruhan URL.</p>',
                        'unlock_after_incorrect_attempts' => 2,
                    ],
                ],
                'review' => [
                    'solution_explanation_html' => '<p>Tujuan sebenarnya adalah finance-nusantara-login.example, berbeda dari portal tepercaya finance.nusantara.example. Indikator tambahan meliputi pengirim yang tidak sama dengan pemasok tercatat, tekanan untuk mengubah rekening, dan permintaan OTP. Jawaban hanya hostname tujuan tanpa protokol dan path.</p>',
                    'security_concept_html' => '<p>HTTPS atau teks tautan yang tampak familier tidak membuktikan identitas bisnis. Verifikasi alamat tujuan, pengirim, proses pembayaran, dan permintaan melalui kanal independen yang telah dipercaya.</p>',
                    'common_mistakes_html' => '<ul><li>Memercayai teks tautan sebagai alamat tujuan.</li><li>Bergantung pada nama yang terdengar resmi.</li><li>Memasukkan URL lengkap alih-alih hostname.</li><li>Memverifikasi melalui alamat Reply-To yang justru mencurigakan.</li></ul>',
                    'remediation_html' => '<p>Latih pemeriksaan tujuan tautan serta verifikasi lewat kanal tepercaya, patuhi kontrol perubahan rekening, jangan pernah membagikan OTP, dan laporkan permintaan pembayaran mencurigakan tanpa menyebarkan tautannya.</p>',
                ],
            ],
        ];
    }
}
