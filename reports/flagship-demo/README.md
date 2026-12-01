# Flagship Demo SecurAware

Environment ini khusus manual QA, demo mentor, screenshot, dan showcase. Database yang di-reset hanya `awareness_flagship_demo`; runner REAL-CASE tetap memakai database terisolasi masing-masing.

## Setup atau reset

PowerShell, dari root repository:

```powershell
. 'C:\path\to\private\demo-runtime.ps1'
php reports/flagship-demo/setup.php
```

Profile runtime lokal memuat konfigurasi database demo, seed password akun, flag CTF, dan verification key. Simpan di luar repository dengan ACL terbatas dan gunakan profile yang sama untuk setup, serve, dan smoke test agar akun serta flag tetap dapat diverifikasi lintas proses. Nilai flag runtime harus sama dengan jawaban kanonis yang dapat diturunkan dari artefak challenge; jangan gunakan flag acak. Command membuat database terisolasi bila belum ada, menjalankan migration, seed deterministik, dan memverifikasi state awal. Menjalankan command yang sama kembali adalah prosedur reset.

## Serve

```powershell
$env:FLAGSHIP_DEMO='1'; . 'C:\path\to\private\demo-runtime.ps1'
$env:FLAGSHIP_DEMO='1'; php reports/flagship-demo/serve.php
```

URL: `http://127.0.0.1:8012`

Smoke test browser (jalankan ketika server aktif):

```powershell
. 'C:\path\to\private\demo-runtime.ps1'
npx playwright test --config=reports/flagship-demo/playwright.config.ts --trace=off
```

Smoke test menggunakan file handoff lokal yang dibatasi ACL dan tidak disimpan di repository. Jangan memasukkan password atau runtime secrets ke command yang dicatat, test source, CI, atau PR.

## Akun dan inventory

Dataset memuat tepat 10 akun: satu Platform Admin, tiga Tenant Admin, dan enam Learner. Setiap akun memiliki password awal unik yang disediakan melalui handoff privat, bukan dokumentasi atau source control.

| Tenant | Tenant Admin | Learner |
|---|---|---|
| Platform | — | — |
| PT Nusantara Digital | `maya.santoso@nusantara.demo.example` | `andi.pratama@nusantara.demo.example`, `rina.putri@nusantara.demo.example` |
| Arunika Services | `nadia.kusuma@arunika.demo.example` | `bagas.mahendra@arunika.demo.example`, `citra.lestari@arunika.demo.example` |
| Sentra Teknologi Indonesia | `reza.kurniawan@sentra.demo.example` | `ayu.wulandari@sentra.demo.example`, `bima.aditya@sentra.demo.example` |

Platform Admin: `platform-admin@securaware.demo.example`.

Tiga Course terbit masing-masing memiliki tiga artikel dan 12 quiz questions. Enam Learner menerima satu assignment:

- `Kenali Phishing & Business Email Compromise (BEC)`: Andi Pratama dan Citra Lestari.
- `Perlindungan Data Pribadi & Social Engineering`: Rina Putri dan Bagas Mahendra.
- `Ransomware: Pengenalan, Respons Awal & Pemulihan Aman`: Ayu Wulandari dan Bima Aditya.

Tiga CTF Event tenant aktif memakai tiga challenge yang sama: IDOR invoice, analisis password-spraying log, dan investigasi link BEC. Setiap event memiliki dua Learner.

Tiga sesi TTX tenant-owned berstatus READY: kompromi akun Finance, ransomware pada layanan bisnis kritis, dan paparan data pelanggan. Setiap skenario memiliki empat inject dan playbook fasilitator khusus.

## State awal utama

- Semua enam Course assignment masih `assigned`; quiz attempts dan Learning Gain belum tersedia.
- Ketiga CTF Event aktif, belum ada solve atau event solve.
- Ketiga sesi TTX masih READY; seluruh inject pending, belum ada score atau AAR.
- Tidak ada phishing campaign atau click evidence.
- Kemajuan demo harus dibuat melalui alur aplikasi yang sah; jangan menulis skor, solve, atau hasil tabletop langsung ke database.

## Peringatan safety

Jangan arahkan command ini ke database development atau production. Setup dan server menolak eksekusi tanpa `FLAGSHIP_DEMO=1`, menolak `APP_ENV=production`, menonaktifkan `DB_URL` secara internal, dan memverifikasi identitas runtime serta owner tepat `awareness_flagship_demo` sebelum reset atau serve.
