# EVENT SCHOOL - Pengujian dan Audit

## Pemeriksaan Sintaks

Pemeriksaan aplikasi (tidak termasuk paket pihak ketiga):

```powershell
$php = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
Get-ChildItem C:\laragon\www\event_certificate -Recurse -Filter *.php |
  Where-Object { $_.FullName -notlike '*\vendor\*' } |
  ForEach-Object { & $php -l $_.FullName }
```

Hasil seluruh file harus menampilkan `No syntax errors detected`.

Jalankan smoke test pada database klona `event_certificate_schedule_smoke`, bukan database berisi data aplikasi. Seluruh fixture ada dalam transaksi yang di-rollback:

```powershell
$env:DB_NAME = 'event_certificate_schedule_smoke'
& $php C:\laragon\www\event_certificate\tests\rfid_schema_smoke.php
& $php C:\laragon\www\event_certificate\tests\schedule_rules_smoke.php
& $php C:\laragon\www\event_certificate\tests\auth_security_smoke.php
```

Tes jadwal memeriksa tanggal batas resmi, penolakan tanggal/jam/durasi di luar aturan, serta bentrok lokasi dan jadwal induk, peserta individu, tim, dan anggota tim. Tes autentikasi memeriksa ambang rate limit serta penyimpanan hash, bukan identitas mentah.

## Pemeriksaan Database

Impor `database/event_certificate.sql`, kemudian jalankan:

```text
database/test_queries.sql
```

Query duplikasi dan hubungan tidak boleh mengembalikan baris pada database bersih.

## Pengujian Fungsional Utama

- Admin dapat login dan logout.
- Peserta dapat login dan logout.
- Peserta tidak dapat membuka dashboard Admin.
- Admin dapat mengelola lomba.
- Peserta individu dapat mendaftar.
- Captain dapat membuat tim dan seluruh anggota.
- Captain tercatat sebagai captain.
- NIS atau identitas utama tidak dibuat duplikat.
- UID hanya dapat dikelola Admin melalui Manajemen RFID.
- Peserta baru tidak dapat mengirim UID melalui registrasi atau pendaftaran tim.
- UID ganda ditolak; kartu dapat dinonaktifkan tanpa menghapus UID.
- Perubahan UID/status masuk ke `rfid_history`.
- Kartu RFID nonaktif tidak lolos verifikasi.
- Kehadiran melalui RFID dan kode berhasil diverifikasi Admin.
- Sesi open atau closed divalidasi backend.
- Absensi ganda ditolak.
- Kehadiran lintas lomba dihitung ALL.
- 4/5 menampilkan belum memenuhi syarat.
- 5/5 menampilkan memenuhi syarat.
- Anggota tim memiliki perhitungan individu.
- Peserta tidak dapat mengubah absensi atau sertifikat.
- PDF dibuat oleh Dompdf.
- Nomor sertifikat unik.
- Peserta 4/5 tidak dapat download.
- Peserta hanya dapat mengunduh sertifikat miliknya.
- Logout hanya dapat diproses lewat POST dengan token CSRF.
- Akses lintas role mendapat halaman 403 yang ramah pengguna.
- Error 404/500 tidak menampilkan detail teknis kepada pengunjung.
- Log aplikasi hanya dapat dilihat Admin dan tidak dapat diakses langsung melalui HTTP.

## Jadwal & Sesi

Jalankan `tests/schedule_rules_smoke.php` pada database klona untuk memeriksa aturan tanggal/waktu dan konflik backend. Tes otomatis ini tidak menjalankan alur HTTP/Admin dan tidak menggantikan pemeriksaan manual berikut:

- Buat jadwal pada 10 dan 17 Desember 2026; tolak 9 dan 18 Desember.
- Tolak sesi sebelum 07.00, setelah 12.00, atau dengan jam selesai tidak lebih besar dari jam mulai.
- Buat dua sesi pada satu jadwal; jalankan generator dua kali dan pastikan tidak ada sesi/kode ganda.
- Pastikan konflik lokasi, peserta langsung, anggota tim, dan tim menolak simpan serta menyebut tanggal, rentang waktu, lokasi, dan sesi yang terkait.
- Edit jadwal/sesi, ubah status, dan hapus jadwal melalui modal konfirmasi; pastikan data sesi/kehadiran tetap ada setelah jadwal induk dihapus.
- Pastikan jadwal draft/cancelled tidak terlihat sebagai jadwal resmi dan sesi di bawah jadwal yang tidak dipublikasikan tidak menerima absensi.
- Login Peserta berbeda dan pastikan hanya jadwal pendaftaran dirinya/tim yang disetujui terlihat serta tidak ada aksi ubah jadwal.
- Periksa kalender minggu/bulan, filter lomba/lokasi/status, navigasi detail, dan tabel pada desktop serta lebar ponsel 360–430 px.

## Pengujian Tampilan

Tampilan menggunakan Bootstrap 5 dan CSS responsif. Pengujian manual disarankan pada:

- Desktop 1280 px atau lebih
- Tablet 768-1024 px
- Smartphone 360-430 px

Periksa:

- Sidebar dan navbar
- Tabel responsif
- Formulir
- Notifikasi
- Modal
- Modal edit dan hapus
- Tombol aksi

## Hasil Audit Terkini

- 45 file PHP non-vendor lulus `php -l`.
- `rfid_schema_smoke.php`, `schedule_rules_smoke.php`, dan `auth_security_smoke.php` lulus pada database klona; semua fixture transaksi di-rollback.
- Browser menguji login role otomatis, login peserta dengan RFID aktif, penolakan akun/kartu nonaktif, masking UID, dan penolakan akses lintas role.
- CRUD sesi manual diuji dari Admin: sesi dibuat, waktu/nama diubah, lalu dihapus dengan konfirmasi. Sesi sementara tidak tersisa.
- Generator diuji idempotensi di database klona: pemanggilan ulang tidak menggandakan sesi.
- Kalender bulan (35 sel) dan minggu (7 hari) dimuat; filter gabungan lomba/lokasi/status menghasilkan tampilan terfilter. Kalender minggu pada 390 px tidak menyebabkan overflow halaman.
- Login diuji pada 1440, 1366, 768, 390, dan 360 px. Shell Admin diuji pada halaman manajemen sesi pada ukuran yang sama; `body.scrollWidth` tidak melebihi lebar halaman. Tabel yang lebar dapat digulir di dalam `.table-responsive`, dan offcanvas tertutup setelah navigasi.
- Console dan `pageerror` browser kosong pada pemeriksaan responsivitas halaman manajemen sesi. Ini bukan pemeriksaan console menyeluruh untuk seluruh route.
- Database aktif setelah migrasi: 7 lomba, 1 peserta, 0 pendaftaran, 0 tim, 1 sesi legacy, 8 jadwal, 0 riwayat RFID, dan 0 percobaan login. Empat sesi draft di database uji yang asalnya tidak dapat dipastikan tetap dipertahankan.
- Seluruh kombinasi filter kalender/detail, CRUD semua fitur lama, jadwal peserta dengan pendaftaran nyata yang disetujui, seluruh halaman pada seluruh breakpoint, dan pembaca RFID fisik belum diuji menyeluruh.
