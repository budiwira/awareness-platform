# Flagship Demo SecurAware

Environment ini khusus manual QA, demo mentor, screenshot, dan showcase. Database yang di-reset hanya `awareness_flagship_demo`; runner REAL-CASE tetap memakai database terisolasi masing-masing.

## Setup atau reset

PowerShell, dari root repository:

```powershell
$env:FLAGSHIP_DEMO='1'; php reports/flagship-demo/setup.php
```

Command membuat database terisolasi bila belum ada, menjalankan migration, seed deterministik, dan memverifikasi state awal. Menjalankan command yang sama kembali adalah prosedur reset.

## Serve

```powershell
$env:FLAGSHIP_DEMO='1'; php reports/flagship-demo/serve.php
```

URL: `http://127.0.0.1:8012`

Smoke test browser (jalankan ketika server aktif):

```powershell
npx playwright test --config=reports/flagship-demo/playwright.config.ts
```

## Akun tenant

Password semua akun: `password` (demo/test only).

| Tenant | Tenant Admin |
|---|---|
| PT Nusantara Digital | `maya.santoso@nusantara.demo.example` |
| Arunika Services | `nadia.kusuma@arunika.demo.example` |
| Sentra Teknologi Indonesia | `reza.kurniawan@sentra.demo.example` |

## Akun learner

| Tenant | Learner |
|---|---|
| PT Nusantara Digital | `andi.pratama@nusantara.demo.example` |
| PT Nusantara Digital | `rina.putri@nusantara.demo.example` |
| PT Nusantara Digital | `dimas.saputra@nusantara.demo.example` |
| PT Nusantara Digital | `fajar.nugroho@nusantara.demo.example` |
| Arunika Services | `bagas.mahendra@arunika.demo.example` |
| Arunika Services | `citra.lestari@arunika.demo.example` |
| Arunika Services | `eko.prabowo@arunika.demo.example` |
| Arunika Services | `laila.ramadhani@arunika.demo.example` |
| Sentra Teknologi Indonesia | `ayu.wulandari@sentra.demo.example` |
| Sentra Teknologi Indonesia | `bima.aditya@sentra.demo.example` |
| Sentra Teknologi Indonesia | `niken.larasati@sentra.demo.example` |
| Sentra Teknologi Indonesia | `yoga.permana@sentra.demo.example` |

## State awal utama

- Andi memiliki Course `Waspada Phishing untuk Tim Finance` berstatus assigned; Pretest, Course, dan Posttest belum disentuh sehingga Learning Gain belum tersedia.
- Challenge standalone `SecurAware Demo — Parameter Objek Tidak Sah` belum diselesaikan Andi.
- Andi terdaftar pada `Event Aktif: Investigasi Individu`; challenge `Investigasi Phishing Event` belum diselesaikan.
- Session `Sesi Utama: Kompromi Kredensial Finance` berstatus READY, belum dimulai, dengan Maya sebagai creator/facilitator dan Andi sebagai participant.

## Peringatan safety

Jangan arahkan command ini ke database development atau production. Setup dan server menolak eksekusi tanpa `FLAGSHIP_DEMO=1`, menolak `APP_ENV=production`, menonaktifkan `DB_URL` secara internal, dan memverifikasi identitas runtime serta owner tepat `awareness_flagship_demo` sebelum reset atau serve.
