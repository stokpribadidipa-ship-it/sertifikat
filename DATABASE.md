# Analisis Database Tahap 1

## Identitas

- Nama aplikasi: EVENT SCHOOL
- Kegiatan: Classmeet SMK PGRI 2 Ponorogo
- Database: `event_certificate`
- Engine: InnoDB
- Character set: `utf8mb4`

## ERD

```mermaid
erDiagram
  ADMINS ||--o{ ATTENDANCE_LOGS : verifies
  PARTICIPANTS ||--o{ EVENT_REGISTRATIONS : registers
  PARTICIPANTS ||--o{ RFID_HISTORY : changes
  ADMINS ||--o{ RFID_HISTORY : manages
  EVENTS ||--o{ EVENT_REGISTRATIONS : receives
  EVENTS ||--o{ TEAMS : contains
  PARTICIPANTS ||--o{ TEAMS : captains
  TEAMS ||--o{ TEAM_MEMBERS : has
  PARTICIPANTS ||--o{ TEAM_MEMBERS : joins
  EVENTS ||--o{ EVENT_SCHEDULES : plans
  EVENT_LOCATIONS ||--o{ EVENT_SCHEDULES : hosts
  EVENT_SCHEDULES ||--o{ EVENT_SESSIONS : groups
  EVENTS ||--o{ EVENT_SESSIONS : schedules
  EVENT_LOCATIONS ||--o{ EVENT_SESSIONS : hosts
  EVENT_SESSIONS ||--o{ EVENT_SESSION_PARTICIPANTS : assigns
  EVENT_SESSIONS ||--o{ EVENT_SESSION_TEAMS : assigns
  PARTICIPANTS ||--o{ EVENT_SESSION_PARTICIPANTS : attends
  TEAMS ||--o{ EVENT_SESSION_TEAMS : competes
  EVENT_SESSIONS ||--o{ ATTENDANCE_LOGS : records
  PARTICIPANTS ||--o{ ATTENDANCE_LOGS : attends
  EVENT_REGISTRATIONS ||--o| CERTIFICATES : issues
  EVENT_SCHEDULES ||--o{ SCHEDULE_CHANGE_LOGS : records
  EVENT_SESSIONS ||--o{ SCHEDULE_CHANGE_LOGS : records

  ADMINS {
    int unsigned id PK
    varchar nama
    varchar username UK
    varchar password
    enum account_status
    timestamp created_at
  }
  PARTICIPANTS {
    int unsigned id PK
    varchar kode_peserta UK
    varchar nama
    varchar nis UK
    varchar kelas
    varchar email UK
    varchar no_wa
    varchar rfid_uid UK
    enum rfid_status
    varchar password
    enum account_status
    timestamp created_at
  }
  AUTH_LOGIN_FAILURES {
    bigint unsigned id PK
    char identity_hash
    char ip_hash
    timestamp attempted_at
  }
  RFID_HISTORY {
    int id PK
    int participant_id FK
    int admin_id FK
    enum action
    varchar old_rfid_uid
    varchar new_rfid_uid
    timestamp created_at
  }
  EVENTS {
    int unsigned id PK
    varchar nama_event UK
    enum jenis_pendaftaran
    text deskripsi
    date tanggal_mulai
    date tanggal_selesai
    varchar lokasi
    varchar poster
    tinyint unsigned min_anggota
    tinyint unsigned max_anggota
    enum status
    timestamp created_at
  }
  TEAMS {
    int unsigned id PK
    int unsigned event_id FK
    varchar nama_tim
    int unsigned captain_id FK
    timestamp created_at
  }
  EVENT_REGISTRATIONS {
    int unsigned id PK
    int unsigned participant_id FK
    int unsigned event_id FK
    int unsigned team_id FK
    enum status
    timestamp registered_at
  }
  TEAM_MEMBERS {
    int unsigned id PK
    int unsigned team_id FK
    int unsigned event_id FK
    int unsigned participant_id FK
    enum role
  }
  EVENT_SESSIONS {
    int unsigned id PK
    int unsigned event_id FK
    int unsigned event_schedule_id FK
    int unsigned location_id FK
    int unsigned template_id FK
    varchar session_code UK
    varchar nama_sesi
    date tanggal
    time waktu_mulai
    time waktu_selesai
    varchar lokasi
    enum status
    timestamp created_at
  }
  EVENT_SCHEDULES {
    int unsigned id PK
    int unsigned event_id FK
    int unsigned location_id FK
    varchar title
    date schedule_date
    time start_time
    time end_time
    enum status
  }
  EVENT_LOCATIONS {
    int unsigned id PK
    varchar name UK
    tinyint is_active
  }
  EVENT_SESSION_PARTICIPANTS {
    int unsigned session_id PK, FK
    int unsigned participant_id PK, FK
    int unsigned registration_id FK
  }
  EVENT_SESSION_TEAMS {
    int unsigned session_id PK, FK
    int unsigned team_id PK, FK
  }
  SCHEDULE_SYSTEM_SETTINGS {
    tinyint id PK
    varchar timezone
    date period_start_date
    date period_end_date
    time day_start_time
    time day_end_time
  }
  SCHEDULE_TIME_SLOTS {
    int unsigned id PK
    varchar label
    time start_time
    time end_time
    tinyint is_break
    tinyint is_active
  }
  SCHEDULE_CHANGE_LOGS {
    bigint unsigned id PK
    int unsigned event_schedule_id FK
    int unsigned event_session_id FK
    int unsigned admin_id FK
    varchar summary
    timestamp created_at
  }
  ATTENDANCE_LOGS {
    int unsigned id PK
    int unsigned participant_id FK
    int unsigned event_session_id FK
    enum metode
    int unsigned verified_by FK
    enum status
    timestamp attended_at
  }
  CERTIFICATES {
    int unsigned id PK
    int unsigned registration_id FK UK
    varchar nomor_sertifikat UK
    date tanggal_terbit
    varchar file_pdf
    timestamp created_at
  }
```

## Daftar Tabel

| Tabel | Fungsi |
|---|---|
| `admins` | Akun Admin, status akses, dan sumber verifikator kehadiran |
| `participants` | Identitas utama peserta, kredensial, status akses, Kode Peserta, UID, dan status RFID |
| `auth_login_failures` | Catatan gagal login dengan hash HMAC identitas dan IP untuk rate limiting |
| `rfid_history` | Riwayat perubahan UID/status RFID beserta Admin yang melakukan perubahan |
| `events` | Tujuh kategori lomba beserta jenis dan batas anggota |
| `teams` | Tim untuk lomba beregu |
| `event_registrations` | Pendaftaran individu setiap peserta atau pendaftaran setiap anggota ke lomba beregu |
| `team_members` | Keanggotaan tim per peserta dan role `captain` atau `member` |
| `event_schedules` | Kegiatan/tanggal/rentang waktu dan status rencana lomba |
| `event_sessions` | Sesi di bawah jadwal, dengan waktu, lokasi, kode unik, dan status absensi |
| `event_locations` | Lokasi yang dikelola Admin dan dipakai lintas sesi pada waktu berbeda |
| `schedule_system_settings` | Periode resmi, timezone, dan batas jam harian |
| `schedule_time_slots` | Template sesi dan jeda yang dipakai generator |
| `event_session_participants` | Penugasan peserta dengan pendaftaran individu yang disetujui |
| `event_session_teams` | Penugasan tim pada sesi untuk lomba beregu |
| `schedule_change_logs` | Catatan perubahan jadwal/sesi beserta Admin dan waktu |
| `attendance_logs` | Kehadiran peserta yang dikonfirmasi Admin |
| `certificates` | PDF sertifikat yang terhubung ke satu pendaftaran |

## Relasi dan Aturan Integritas

- Satu peserta memiliki satu identitas utama. NIS, kode peserta, UID RFID, dan email memiliki constraint unik.
- `admins.account_status` dan `participants.account_status` membatasi login ke akun aktif; guard memeriksa ulang status pada setiap request terproteksi.
- `auth_login_failures` menyimpan HMAC identitas dan alamat IP, bukan nilai aslinya; data lama dari satu hari dibersihkan bertahap.
- Hanya Admin yang mengelola kartu RFID; UID yang nonaktif tetap tercatat, tetapi tidak dapat dipakai untuk absensi.
- Perubahan UID/status RFID dicatat dalam `rfid_history` dan tidak menghapus riwayat kehadiran.
- `event_registrations(participant_id, event_id)` mencegah pendaftaran ganda pada lomba yang sama.
- `teams.event_id` memastikan satu tim hanya terkait satu lomba.
- `team_members.event_id` diduplikasi secara terkendali untuk mencegah peserta bergabung ke dua tim pada lomba yang sama melalui `UNIQUE(participant_id,event_id)`.
- Foreign key komposit memastikan `team_id` pada pendaftaran dan anggota sesuai dengan lomba yang sama.
- `team_members(team_id,participant_id)` mencegah duplikasi anggota dalam tim.
- Trigger memastikan captain adalah peserta yang tepat, role captain tunggal, dan setiap anggota memiliki pendaftaran pada timnya.
- `attendance_logs(participant_id,event_session_id)` mencegah absensi ganda.
- Periode awal jadwal adalah 10–17 Desember 2026 pukul 07.00–12.00 `Asia/Jakarta`; validasi tanggal dan waktu dilakukan di backend.
- Satu jadwal dapat memiliki banyak sesi. Kode sesi unik; generator memakai satu template aktif per jadwal dan tidak membuat pertandingan atau penugasan fiktif.
- Foreign key `event_sessions.event_schedule_id` memakai `ON DELETE SET NULL`, sehingga penghapusan jadwal induk tidak menghapus sesi atau riwayat absensinya.
- Penugasan peserta mengacu ke pendaftaran peserta-lomba yang sama; penugasan tim mengacu ke tim-lomba yang sama. Aplikasi hanya menawarkan pendaftaran yang disetujui dan memeriksa bentrok lokasi, peserta, serta anggota/tim.
- Sesi yang mempunyai jadwal induk hanya dapat dipakai untuk absensi saat jadwal induk berstatus `published` atau `ongoing`. Sesi lama tanpa jadwal induk tetap dipertahankan.
- Trigger absensi hanya menerima sesi berstatus `open`, pendaftaran yang disetujui, dan sumber verifikator Admin.
- `certificates.registration_id` dan nomor sertifikat bersifat unik. Trigger penerbitan memeriksa minimum lima kehadiran valid lintas lomba.
- Foreign key menggunakan `RESTRICT` untuk riwayat yang tidak boleh hilang dan `CASCADE` hanya untuk data turunan yang aman, terutama anggota dari penghapusan tim.

## Primary Key, Foreign Key, dan Penghapusan

Semua tabel menggunakan integer `UNSIGNED` sebagai primary key dan InnoDB. Foreign key memakai `ON UPDATE CASCADE`. Tindakan hapus memakai `RESTRICT` untuk participant, event, registration, attendance, certificate, admin verifikator, dan relasi historis. Penghapusan tim dibatasi bila masih digunakan pendaftaran. Anggota tim menggunakan `CASCADE` dari tim karena mereka merupakan turunan langsung tim.

## Query Pengujian

File SQL juga menyediakan view `v_attendance_progress` untuk menghitung total kehadiran ALL dan query pemeriksaan integrity sebagai komentar.

Perhitungan resmi:

```sql
SELECT
  p.id,
  p.nama,
  COUNT(DISTINCT CASE
    WHEN al.status = 'valid' THEN al.event_session_id
  END) AS total_kehadiran
FROM participants p
LEFT JOIN attendance_logs al ON al.participant_id = p.id
GROUP BY p.id, p.nama;
```

Pemeriksaan wajib di `database/event_certificate.sql`:

- Pendaftaran ganda
- Peserta bergabung pada dua tim dalam lomba yang sama
- Absensi ganda
- Hubungan captain dan anggota
- Kehadiran diverifikasi oleh Admin
- Peserta yang memenuhi dan belum memenuhi lima kehadiran

## Status Implementasi Tahap 1

File SQL dan dokumentasi analisis database telah dibuat.

## Hasil Pengujian Tahap 1

Pengujian telah dijalankan pada MySQL 8.4.3 yang disediakan Laragon:

- Import `database/event_certificate.sql` berhasil.
- Semua sembilan tabel aplikasi beserta view `v_attendance_progress` tersedia.
- Tujuh kategori lomba awal berhasil dimuat.
- Satu akun Admin awal tersedia dengan username `admin`. Password awal adalah `admin123`.
- Pendaftaran ganda: hasil pemeriksaan `0`.
- Peserta dalam dua tim pada lomba yang sama: hasil pemeriksaan `0`.
- Absensi ganda dalam satu sesi: hasil pemeriksaan `0`.
- Captain tanpa keanggotaan role `captain`: hasil pemeriksaan `0`.
- Verifikator kehadiran bukan Admin: hasil pemeriksaan `0`.
- Transaksi captain dan dua anggota berhasil dibuat dan dibatalkan dalam pengujian.
- Lima sesi kehadiran valid berhasil dihitung sebagai `5/5` dan transaksi penerbitan sertifikat uji berhasil divalidasi, kemudian dibatalkan.

## Tambahan Jadwal & Sesi

Tabel tambahan dibuat oleh `database/migrations/2026_12_10_schedule_management.sql`, setelah skema dasar diimpor. Migrasi ini berlaku satu kali untuk database instalasi baru maupun lama yang menggunakan skema dasar aplikasi; backup diperlukan sebelum diterapkan pada database yang telah berisi data. Jangan mengimpor ulang file dasar yang berisi `DROP TABLE`.

Jadwal menyimpan kategori/kegiatan, rentang tanggal dan waktu, lokasi utama opsional, serta status `draft`, `published`, `ongoing`, `completed`, atau `cancelled`. Sesi merupakan bagian dari jadwal dengan kategori lomba, tanggal/waktu, lokasi, kode unik, template opsional, dan status sesi lama yang tetap mendukung absensi. `ON DELETE SET NULL` pada relasi jadwal induk mempertahankan sesi dan absensi saat jadwal dihapus.

Periode awal disimpan di `schedule_system_settings`: `Asia/Jakarta`, 10–17 Desember 2026, 07.00–12.00. Admin dapat mengubah pengaturan melalui halaman Pengaturan; backend memvalidasi tanggal, durasi, serta template terhadap periode. Seed jadwal awal seluruhnya draft. Generator memakai `schedule_time_slots`, melewati template istirahat, menghindari pembuatan ganda, dan tidak mengarang peserta atau pertandingan.

`event_session_participants` menghubungkan sesi ke pendaftaran individu yang sesuai; `event_session_teams` menghubungkan sesi ke tim lomba. Backend hanya menawarkan pendaftaran approved dan mendeteksi tumpang tindih lokasi, peserta langsung, anggota tim, serta tim. Sesi yang terkait jadwal belum published/ongoing tidak dapat dipakai untuk absensi. Sesi legacy dibiarkan tanpa jadwal induk.

Batas anggota yang tersimpan di database saat ini tidak berubah:

| Kategori | Jenis | Min–maks anggota |
|---|---|---:|
| Karambol | Individu | 1–1 |
| Tenis Meja Individu | Individu | 1–1 |
| Tenis Meja Beregu | Beregu | 2–4 |
| Catur | Individu | 1–1 |
| Voli | Beregu | 6–12 |
| Basket | Beregu | 5–12 |
| Futsal | Beregu | 5–12 |

Verifikasi smoke terbaru: `tests/schedule_rules_smoke.php` lulus pada database klona dengan fixture di-rollback. Tes PHP ini memeriksa batas tanggal/waktu dan konflik lokasi, jadwal induk, peserta, tim, dan anggota tim; tes tersebut bukan pengganti pengujian alur Admin/Peserta melalui browser.

## Tambahan Autentikasi

Skema instalasi baru mencakup `account_status` pada `admins` dan `participants`, dengan nilai awal `active`, serta tabel `auth_login_failures`. Untuk database lama, jalankan `database/migrations/2026_12_10_auth_security.sql` satu kali setelah backup terverifikasi. Migrasi tidak mengubah akun atau kredensial yang sudah ada; semua akun lama menjadi aktif melalui default kolom.

Pembatasan menggunakan rolling window 15 menit: maksimum lima kegagalan per identitas atau 25 kegagalan per IP. Identitas dan alamat IP disimpan sebagai HMAC agar tidak dicatat mentah dalam tabel ini. Set `APP_KEY` secara aman pada environment deployment; fallback di source hanya untuk pengembangan lokal. Tabel tidak memiliki foreign key ke akun supaya percobaan untuk identitas yang tidak dikenal tidak mengungkap keberadaan akun.

## Tambahan Penyempurnaan (Refinements)

Migrasi `database/migrations/2026_12_10_refinements.sql` melakukan perubahan aditif yang aman tanpa menghapus data lama:

1. Menambahkan kolom `certificates.keterangan_penghargaan VARCHAR(255) NULL` setelah `nomor_sertifikat` untuk menyimpan keterangan penghargaan opsional pada sertifikat.
2. Mengisi `certificate_settings.nama_kepala_sekolah` dengan `Agus Salim, S.Kom.` pada baris `id = 1` bila masih `NULL` atau kosong.
3. Memperbarui trigger `trg_attendance_before_insert` agar variabel `v_session_status` bertipe `VARCHAR(20)` (menghindari galat pemotongan enum untuk status `draft`/`published`/`ongoing`/`completed`) serta memvalidasi langsung bahwa sesi berjadwal induk hanya menerima absensi bila jadwal induk berstatus `published` atau `ongoing`.
