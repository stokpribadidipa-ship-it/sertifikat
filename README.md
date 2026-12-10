# EVENT SCHOOL — Sistem Manajemen Classmeet SMK PGRI 2 Ponorogo

**EVENT SCHOOL** adalah aplikasi web pengelolaan kegiatan **Classmeet SMK PGRI 2 Ponorogo** (10–17 Desember 2026, pukul 07.00–12.00 WIB, zona waktu `Asia/Jakarta`). Sistem mencakup registrasi peserta, pendaftaran lomba individu dan beregu, pengelolaan tim, penjadwalan sesi dengan deteksi konflik, manajemen kartu RFID, verifikasi kehadiran lintas lomba (aturan ALL 5/5), penerbitan serta verifikasi sertifikat PDF, monitoring error, dan modul pengujian 18 kriteria.

---

## 1. Tujuan Aplikasi

- Mengelola 7 cabang lomba resmi Classmeet SMK PGRI 2 Ponorogo:
  1. **Futsal** (beregu)
  2. **Basket** (beregu)
  3. **Voli** (beregu)
  4. **Catur** (individu)
  5. **Tenis Meja Individu** (individu)
  6. **Tenis Meja Beregu** (beregu)
  7. **Karambol** (individu)
- Menyatukan identitas peserta (kode peserta unik & akun individu) untuk pendaftaran individu maupun beregu.
- Memverifikasi kehadiran secara terpusat melalui Kode Peserta atau kartu RFID (verifikasi oleh Admin).
- Menghitung progres kehadiran **ALL 5/5** lintas seluruh lomba untuk membuka akses sertifikat digital PDF A4 landscape.

---

## 2. Teknologi yang Digunakan

- **Backend**: PHP Native 8.3 (`declare(strict_types=1)`), PDO MySQL
- **Database**: MySQL 8.4 / MariaDB (`InnoDB`, `utf8mb4`)
- **Frontend**: Bootstrap 5.3.3, Bootstrap Icons 1.11.3, Vanilla JavaScript, CSS kustom (`assets/css/app.css`)
- **PDF Generator**: Dompdf (`dompdf/dompdf` via Composer)
- **Server Lokal**: Laragon (Apache + MySQL)

---

## 3. Fitur Utama

- **Autentikasi & RBAC**: Login otomatis mendeteksi role Admin atau Peserta dari database (tanpa dropdown role), password hashing (`password_hash`/`password_verify`), session regeneration, CSRF protection, dan rate limiting login (`auth_login_failures`).
- **Registrasi & Peserta**: Registrasi mandiri dengan pembuatan `kode_peserta` unik otomatis (`PS-YYYY-XXXXXX`), validasi duplikasi NIS/email, dan manajemen data peserta oleh Admin.
- **Lomba & Tim**: Pendaftaran lomba individu dan beregu. Ketua tim (captain) dan seluruh anggota memiliki akun peserta masing-masing; captain dapat mengelola tim sesuai batas anggota lomba.
- **Jadwal & Sesi**: Periode 10–17 Desember 2026 pukul 07.00–12.00 WIB, tampilan kalender (minggu/bulan) & daftar, generator sesi draft, manajemen lokasi, serta deteksi konflik lokasi, peserta, dan tim.
- **Manajemen RFID**: Pendaftaran, penggantian, aktivasi/nonaktif UID oleh Admin, riwayat audit (`rfid_history`), cek/uji UID keyboard-HID, dan tampilan UID tersamarkan (read-only) untuk Peserta.
- **Kehadiran & Progres ALL 5/5**: Verifikasi kehadiran oleh Admin via kode peserta atau RFID pada sesi berstatus `open` dan jadwal terbit, pencegahan absensi ganda, status `Hadir (Valid)`, dan progres `0/5` hingga `5/5`.
- **Sertifikat Digital PDF**: PDF A4 landscape formal (putih/krem muda, aksen hijau tua & emas), nama Kepala Sekolah **Agus Salim, S.Kom.**, area tanda tangan & stempel kosong, nomor sertifikat unik, verifikasi nomor sertifikat Admin, serta penguncian unduhan bila kehadiran `< 5/5`.
- **Monitoring Error & Pengujian**: Log terstruktur dengan penyensoran data sensitif serta halaman **Pengujian Aplikasi** khusus Admin untuk memeriksa 18 kriteria wajib dan keamanan.

---

## 4. Struktur Folder

```text
event_certificate/
├── admin/
│   ├── absensi/          # Verifikasi kehadiran, riwayat, progres ALL 5/5
│   ├── jadwal/           # Kalender jadwal, sesi, lokasi, pengaturan periode
│   ├── lomba/            # CRUD cabang lomba
│   ├── pendaftaran/      # Persetujuan pendaftaran individu & tim
│   ├── peserta/          # Manajemen peserta
│   ├── rfid/             # Manajemen & cek UID RFID
│   ├── sertifikat/       # Penerbitan, verifikasi, unduh, pengaturan sertifikat
│   ├── tim/              # Manajemen tim beregu
│   ├── dashboard.php     # Statistik & aktivitas Admin
│   ├── logs.php          # Monitoring Error (Admin only)
│   ├── pengujian.php     # Modul Pengujian 18 Kriteria (Admin only)
│   └── profil.php        # Profil Admin
├── peserta/
│   ├── lomba/            # Daftar lomba terbuka
│   ├── pendaftaran/      # Lomba saya & daftar tim beregu
│   ├── sertifikat/       # Daftar & unduh sertifikat milik sendiri
│   ├── tim/              # Informasi & kelola tim (captain)
│   ├── absensi.php       # Riwayat kehadiran saya
│   ├── dashboard.php     # Ringkasan akun peserta
│   ├── jadwal.php        # Kalender & daftar jadwal resmi
│   ├── kartu.php         # Kartu peserta
│   ├── profil.php        # Profil saya
│   ├── progres.php       # Progres ALL 5/5 saya
│   └── rfid.php          # Info status RFID tersamarkan (read-only)
├── auth/                 # Login, registrasi peserta, logout (POST + CSRF)
├── assets/css/           # Tema & gaya responsif (Bootstrap 5 overrides)
├── certificates/         # Aset logo resmi & output PDF sertifikat
├── config/               # Konfigurasi koneksi PDO MySQL
├── database/             # Skema SQL utama, migrasi aman, query uji
├── errors/               # Halaman error HTTP 403/404/500 generik
├── includes/             # Bootstrap session/security/logging & shell sidebar
├── models/               # Logika domain absensi, jadwal, dan sertifikat
├── storage/logs/         # File log aplikasi (app.log) & state pengujian
├── tests/                # Smoke tests & suite 18 kriteria terisolasi
└── vendor/               # Dependensi Composer (Dompdf)
```

---

## 5. Struktur Database

Database `event_certificate` memakai InnoDB (`utf8mb4`):
- Akun & Keamanan: `admins`, `participants`, `auth_login_failures`, `rfid_history`
- Lomba & Tim: `events`, `teams`, `team_members`, `event_registrations`
- Jadwal & Sesi: `event_schedules`, `event_sessions`, `event_locations`, `schedule_system_settings`, `schedule_time_slots`, `event_session_participants`, `event_session_teams`, `schedule_change_logs`
- Kehadiran & Sertifikat: `attendance_logs`, `certificates`, `certificate_settings`, view `v_attendance_progress`

Rincian ERD, foreign key, dan trigger tersedia di [DATABASE.md](DATABASE.md).

---

## 6. Pembagian Role

- **Admin**: Akses penuh pengelolaan lomba, peserta, pendaftaran, tim, jadwal/sesi, RFID, verifikasi kehadiran, penerbitan & verifikasi sertifikat, monitoring error, dan pengujian aplikasi. Admin tidak dapat login menggunakan kartu RFID peserta.
- **Peserta**: Hanya dapat mengakses profil pribadi, kartu peserta, pendaftaran lomba, informasi tim (captain dapat mengelola anggota sesuai aturan lomba), status RFID tersamarkan, jadwal terpublikasi, riwayat kehadiran pribadi, progres ALL 5/5 pribadi, dan unduh sertifikat miliknya sendiri.

---

## 7. Instalasi & Konfigurasi

1. Letakkan proyek pada `C:\laragon\www\event_certificate`.
2. Pastikan dependensi Composer (`dompdf/dompdf`) terpasang:
   ```powershell
   Set-Location C:\laragon\www\event_certificate
   & C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe C:\laragon\bin\composer\composer.phar install
   ```
3. **Database baru (instalasi bersih)**:
   Impor `database/event_certificate.sql`, lalu jalankan `database/migrations/2026_12_10_schedule_management.sql` satu kali.
4. **Database lama yang sudah berisi data**:
   > Backup database terlebih dahulu! Jangan mengimpor ulang `database/event_certificate.sql` karena berisi `DROP TABLE`.  
   Jalankan migrasi aditif yang belum diterapkan satu kali secara berurutan:
   - `database/migrations/2026_12_10_rfid_management.sql`
   - `database/migrations/2026_12_10_schedule_management.sql`
   - `database/migrations/2026_12_10_auth_security.sql`
   - `database/migrations/2026_12_10_refinements.sql`
5. Sesuaikan koneksi database di `config/database.php` (atau via environment variable `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS`, dan `APP_KEY` untuk lingkungan produksi).

---

## 8. Cara Menjalankan Aplikasi

1. Jalankan Apache dan MySQL di Laragon.
2. Buka `http://localhost/event_certificate/` di browser.
3. Akun Admin bawaan instalasi lokal: username `admin` (segera ubah password bawaan melalui menu **Profil Admin** sebelum digunakan di lingkungan produksi).

---

## 9. Cara Pengujian

1. **Pemeriksaan Sintaks PHP**:
   ```powershell
   $php = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
   Get-ChildItem -Recurse -Filter *.php | Where-Object { $_.FullName -notlike '*\vendor\*' } | ForEach-Object { & $php -l $_.FullName }
   ```
2. **Smoke Test Terisolasi & Suite 18 Kriteria** (menggunakan database klona `event_certificate_schedule_smoke`):
   ```powershell
   $env:DB_NAME = 'event_certificate_schedule_smoke'
   & $php tests\rfid_schema_smoke.php
   & $php tests\schedule_rules_smoke.php
   & $php tests\auth_security_smoke.php
   & $php tests\suite_18_criteria.php
   ```
3. **Antarmuka Pengujian Admin**: Buka menu **Pengujian Aplikasi** (`admin/pengujian.php`) dan klik **Jalankan Uji Otomatis**.
4. Laporan pengujian lengkap tersedia di [TESTING_REPORT.md](TESTING_REPORT.md) dan panduan rinci di [TESTING.md](TESTING.md).

---

## 10. Integrasi Perangkat RFID

- Aplikasi mendukung reader RFID USB mode **keyboard-HID** yang mengetikkan UID ke kolom fokus lalu mengirimkan tombol `Enter`.
- **Admin** mendaftarkan, mengganti, mengaktifkan/menonaktifkan UID dan dapat menguji pembacaan UID pada menu **Manajemen RFID** (`admin/rfid/index.php`).
- UID yang belum terdaftar atau kartu berstatus `inactive` ditolak saat login maupun verifikasi kehadiran.
- Catatan: Simulasi software tidak menggantikan pengujian perangkat RFID fisik. Uji kartu nyata harus dilakukan langsung dengan reader terhubung dan dicatat pada halaman **Pengujian Aplikasi**.

---

## 11. Cara Membuat & Memverifikasi Sertifikat

1. Pastikan peserta memiliki pendaftaran berstatus `approved` dan mencapai minimal **5 kehadiran valid** lintas lomba (`5/5`).
2. Admin membuka menu **Sertifikat** (`admin/sertifikat/index.php`), dapat mengisi keterangan penghargaan opsional, lalu menekan **Terbitkan** untuk menghasilkan PDF A4 landscape.
3. Untuk memverifikasi keaslian sertifikat, Admin memasukkan nomor sertifikat (misal `CLASSMEET/2026/00001`) pada kotak **Verifikasi Nomor Sertifikat** di `admin/sertifikat/index.php`.
4. Untuk mengganti logo resmi sekolah dari aset lokal atau penanggung jawab, buka **Pengaturan Sertifikat** (`admin/sertifikat/pengaturan.php`). Nama kepala sekolah bawaan adalah **Agus Salim, S.Kom.** dengan area tanda tangan dan stempel disediakan kosong.
