# Learning Canonicalization Release Gate

Dokumen ini menetapkan command QA yang didukung setelah LEARNING-CANON-A sampai
LEARNING-CANON-F. Dokumen ini tidak mengubah semantics produk atau memberikan
izin untuk menghapus data legacy.

## Authoritative backend commands

Seluruh Unit dan Feature suite:

```bash
composer test
```

Course-only, termasuk lifecycle, RLS, IDOR, concurrency, assessment exhaustion,
certificate, private media, remediation, dan reporting:

```bash
composer test:course
```

Runner global menggunakan `awareness_testing`; runner Course menggunakan
`awareness_course_testing`. Keduanya:

- menonaktifkan `DB_URL` agar konfigurasi tidak diam-diam mengarah ke database lain;
- memverifikasi identitas database runtime dan owner sebelum setup destruktif;
- menetapkan marker database test yang diperiksa Course safety guard;
- mengelola `.env.testing` sementara dan membersihkannya setelah proses selesai.

`php artisan test` langsung bukan command suite yang didukung. Command tersebut
membaca credential PHPUnit, tetapi tidak menetapkan `GLOBAL_TEST_DATABASE` atau
`COURSE_TEST_DATABASE`; akibatnya Course identity guard menolak setup dan child
process concurrency tidak pernah mencapai ready state. Kegagalan itu termasuk
kategori **test harness/database isolation requirement**, bukan alasan untuk
melemahkan guard atau production code.

## Quality and browser gates

```bash
vendor/bin/pint --test
vendor/bin/phpstan analyse
npm run build
php tests/Support/run-course-qa-playwright.php
```

Build harus selesai sebelum Playwright karena runner menyajikan asset dari
`public/build`. Browser runner menggunakan `awareness_course_testing`, runtime
role `awareness_app`, owner test role yang dikonfigurasi, dan session berbasis
file untuk login lintas request.

## CI contract

`.github/workflows/ci.yml` wajib menjalankan:

- dependency audit;
- Pint;
- Larastan;
- Vite production build;
- `composer test` pada PostgreSQL dengan role runtime/owner dan RLS.

Suite global mencakup seluruh Course tests dengan marker global terisolasi.
`composer test:course` tetap command developer/release terfokus untuk diagnosis
dan bukti Course yang mudah dibaca.

## Deployment contract

- Jalankan migration dengan koneksi `pgsql_owner`; runtime tetap memakai role
  aplikasi non-owner.
- Tetapkan `LEGACY_LEARNING_CUTOVER_AT` secara eksplisit dan identik pada HTTP,
  queue, dan worker. Default repository hanya merupakan checkpoint canonical,
  bukan pengganti konfigurasi deployment yang disetujui.
- Jangan menjalankan `DemoSeeder` di produksi.
- Perubahan ini tidak menambah secret, queue/cache/session requirement, atau
  dependency baru.

## Legacy retirement trigger

Retirement runtime legacy baru dapat dimulai setelah seluruh kondisi ini benar:

```text
active_legacy_assignments = 0
+ retention/export approval
+ media archival decision
+ reporting retention decision
```

Sampai saat itu, compatibility runtime, read-only history, authorized media,
formula-safe export, badges, dan audit evidence tetap dipertahankan sesuai
`docs/learning-legacy-retirement-manifest.md`.
