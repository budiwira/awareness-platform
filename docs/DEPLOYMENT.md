# Deployment

## Prinsip Least Privilege

- Koneksi aplikasi (`pgsql`) memakai role **app**: hanya DML,
  tidak bisa CREATE/ALTER/DROP.
- Koneksi migrasi (`pgsql_owner`) dipakai **sekali** saat deploy
  untuk `migrate`, lalu tidak dipakai runtime.
- RLS aktif di semua tabel data; verifikasi dengan
  `SELECT relname, relrowsecurity FROM pg_class WHERE relrowsecurity;`

## Checklist Produksi

- [ ] `APP_ENV=production`, `APP_DEBUG=false`
- [ ] HTTPS wajib (HSTS sudah dikirim middleware SecurityHeaders)
- [ ] Generate key baru: `php artisan key:generate`
- [ ] Konfigurasi 2 koneksi DB (app & owner)
- [ ] Tetapkan `LEGACY_LEARNING_CUTOVER_AT` ke timestamp cutover yang disetujui;
      nilainya harus identik pada HTTP dan queue/worker.
- [ ] `php artisan migrate --database=pgsql_owner --force`
- [ ] `php artisan db:seed --class=PlanSeeder --force` (plan wajib ada)
- [ ] `npm run build`
- [ ] `php artisan config:cache && php artisan route:cache`
- [ ] Backup terjadwal: `pg_dump` harian (role owner)
- [ ] Seeder demo (`DemoSeeder`) **JANGAN** dijalankan di produksi

## Learning release gate

Sebelum deployment perubahan learning, jalankan command authoritative berikut:

```bash
composer test
composer test:course
vendor/bin/pint --test
vendor/bin/phpstan analyse
npm run build
php tests/Support/run-course-qa-playwright.php
```

`composer test` adalah suite seluruh aplikasi dengan database `awareness_testing`.
`composer test:course` adalah gate Course terfokus dengan database
`awareness_course_testing`. Keduanya memverifikasi runtime/owner database dan
menolak target yang bukan database test terisolasi. `php artisan test` langsung
tidak menyediakan marker keselamatan tersebut dan bukan command release gate.

## Rollback

Migrasi memiliki `down()`; rollback hanya via role owner.
