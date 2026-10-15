# Panduan Pengguna

## Super Admin
1. **Tenants** → buat organisasi (slug otomatis).
2. **Content → Courses** → buat Course Draft → tambahkan Learning Item **Case Study**.
   Menu Platform **Case Studies** standalone sudah dipensiunkan. URL legacy tetap tersedia
   sebagai arsip baca-saja dan menyediakan tautan kembali ke Courses. **Impor Case Study
   Legacy** pada Course Draft hanya menyalin konten, bukan histori learner.
3. **Plans & Billing** → kelola paket.
4. **Reports** → pantau awareness lintas organisasi.
5. **Tabletop Scenarios** → buat draft revision dan susun inject, lalu terbitkan
   revision yang siap. Revision yang sudah terbit tidak dapat diubah; gunakan draft
   revision baru untuk perubahan berikutnya. Mengarsipkan skenario tidak mengubah
   histori Session yang sudah dibuat.

## Tenant Admin
1. **Users** → tambah manual atau import CSV (`name,email,role`).
2. **Training** → tugaskan modul; user mendapat notifikasi.
3. **Tabletop Sessions** → pilih skenario dan Playbook → siapkan tim serta peserta.
   Pembuat sesi dapat memetakan co-facilitator saat **Draft** atau **Ready**; hanya
   pembuat yang dapat mengubah pemetaan tersebut atau membatalkan sesi. Untuk
   Playbook terstruktur, pembuat atau co-facilitator terpetakan menetapkan Primary
   dan Support pada fase yang relevan, lalu menandai sesi **Ready**. Keduanya dapat
   menjalankan inject dari Facilitator Console, menjeda/melanjutkan sesi, memulihkan
   tampilan ke status server terbaru, menyelesaikan Debrief (rating, Evidence,
   Finding, Action Item, dan AAR), lalu memfinalisasi sesi untuk membuka Result.
   Roster terkunci setelah runtime dimulai; sesi terminal tetap baca-saja. Sesi lama
   V1 tetap dapat dibaca. Jika entitlement TTX tidak aktif, runtime nonterminal tidak
   tersedia sampai entitlement dipulihkan; histori **Completed** dan **Cancelled**
   tetap tersedia bagi pengguna yang memang berwenang.
4. **Reports** → lihat skor per anggota; **Download CSV** untuk manajemen.
5. **Billing** → pilih plan sesuai jumlah user.

## User
1. **Training** → baca materi → quiz (skor lulus 70).
2. **Course Saya** → buka Case Study di dalam Course dan kirim keputusan satu kali. Halaman
   **Case Studies** legacy hanya menampilkan partisipasi lama: aktivitas yang masih berjalan
   dapat dilanjutkan selama akses aktif, sedangkan hasil selesai tetap menjadi histori
   baca-saja tanpa retry/restart.
3. **CTF** → submit flag; poin masuk skor.
4. **Tabletop — My Exercises** → buka briefing tim, lalu isi keputusan, alasan,
   tindakan segera, dan koordinasi/handoff untuk inject aktif. Respons dapat
   diperbarui bersama anggota tim sampai fasilitator mengunci inject; Result
   tersedia setelah sesi selesai.
5. **My Score** → pahami 5 komponen skor Anda.
6. **Notifikasi** → pantau penugasan baru.
