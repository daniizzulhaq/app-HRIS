# IBL-HRIS - PT INDONESIA BAHARI LESTARI

Aplikasi Laravel 12, Blade, Tailwind CSS, Chart.js dan database MySQL. Role mengikuti revisi kebutuhan: Staff HRD/Payroll, Staff HRD/Legal, SPV HRD, Manager, Owner/Direktur, dan Karyawan.

## Menjalankan di workspace ini

Dependensi, aset build, database dan data contoh sudah tersedia. Jalankan dari PowerShell:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\start.ps1
```

Buka **http://127.0.0.1:8000**. Aplikasi memakai server MySQL/MariaDB XAMPP pada port **3306**, database **hrdd**, username **root**, password kosong. Nyalakan MySQL melalui XAMPP Control Panel sebelum menjalankan script. Data proyek telah dipindahkan ke server ini; `storage/mysql` menyimpan salinan instance sebelumnya dan tidak dijalankan oleh script startup.

Jika database sudah berjalan, aplikasi juga dapat dijalankan dengan `php artisan serve --host=127.0.0.1 --port=8000`.

## Membuka link publik dengan satu klik

1. Nyalakan **MySQL di XAMPP** pada port **3306** dan sambungkan komputer ke internet.
2. Klik dua kali **`BUKA-PUBLIK.bat`** di folder proyek ini.
3. Tunggu terminal menampilkan **WEBSITE SUDAH PUBLIK**. Browser otomatis membuka halaman login HTTPS.
4. Salin alamat dari terminal atau **`LINK-PUBLIK.txt`** untuk dibagikan. Sesudah terhubung, **`BUKA-LINK-PUBLIK.url`** juga dapat diklik untuk membuka browser kembali.
5. Biarkan terminal terbuka selama aplikasi perlu diakses. Tekan **Q**, **Ctrl+C**, atau tutup jendela untuk menghentikan link publik.

Launcher menggunakan **Cloudflare Quick Tunnel**, tanpa akun Cloudflare atau domain. URL acak `https://....trycloudflare.com` berubah setiap kali tunnel baru dibuat dan berakhir ketika proses tunnel berhenti. Ini adalah akses sementara; URL tetap memerlukan konfigurasi named tunnel dan domain. Lihat [panduan resmi Cloudflare](https://developers.cloudflare.com/tunnel/get-started/quick-tunnels/).

Login dan pembatasan enam role tetap berlaku pada URL publik. Gunakan akun di bawah atau akun operasional yang telah dibuat. Konfigurasi `.env` lokal tidak diubah. Server publik memakai port loopback kosong antara 8012–8022, mode production tanpa debug, aset hasil build, serta cookie sesi HTTPS tersendiri. Windows Job Object menghentikan server publik dan tunnel saat terminal ditutup; server lokal lain dan MySQL tidak dihentikan.

`cloudflared` sudah tersedia di `.tools/cloudflared.exe` pada workspace ini. Pada salinan proyek yang belum memiliki binary tersebut, launcher memakai `cloudflared` di PATH atau mengunduh executable Windows dari repositori resmi Cloudflare. Jika koneksi gagal, periksa internet, izin firewall, dan `storage/app/private/public-tunnel/tunnel.err.log`, lalu klik ulang launcher.

Untuk memeriksa aplikasi, aset HTTPS dan cookie tanpa membuka tunnel publik:

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File .\start-public.ps1 -CheckOnly
```

## Akun contoh

Password seluruh akun contoh: **`PeopleOS!2026`**. Password dapat diganti pada menu Profil Saya.

| Role | Email |
| --- | --- |
| Staff HRD / Payroll | hrd.payroll@peopleos.test |
| Staff HRD / Legal | hrd.legal@peopleos.test |
| SPV HRD | spv.hrd@peopleos.test |
| Manager | manager@peopleos.test |
| Owner / Direktur | owner@peopleos.test |
| Karyawan | karyawan@peopleos.test |
| Leader | leader@peopleos.test |

Seeder berisi 32 karyawan contoh, 6 departemen, jadwal reguler, rekap kehadiran, kontrak, dokumen contoh, pengajuan, kandidat dan penilaian. Seeder tidak menimpa data karyawan yang sudah ada. Identitas, rekening, perusahaan, dokumen dan nilai konfigurasi contoh bukan data operasional perusahaan.

## Alur penggunaan

1. Staff HRD/Payroll mengelola karyawan, keluarga, riwayat jabatan, organisasi, dokumen, kontrak, dan surat. SPV menghubungkan akun ke karyawan melalui Akun & Hak Akses. Atasan langsung harus mempunyai akun Manager.
2. Akun Karyawan mempunyai tepat tiga menu utama: Pengajuan cuti, Informasi absensi, dan Penilaian kinerja / KPI. Cuti diajukan kepada atasan yang ditetapkan, lalu diverifikasi SPV HRD. Payroll menerima pengajuan final; tidak dapat menyetujui atau memverifikasi cuti. Pengajuan sendiri harus diputus pengguna lain.
3. Staff HRD/Payroll melengkapi rekap; SPV HRD memvalidasi rekap bulanan. Halaman periode payroll otomatis menampilkan rekap setiap karyawan dan data yang belum lengkap. Validasi hanya sesudah bulan berakhir, seluruh pengajuan diproses, dan catatan hari kerja lengkap. Alpa dicatat eksplisit; koreksi Cuti/Izin/Sakit memerlukan pengajuan final yang sesuai.
4. Staff HRD/Legal atau SPV memeriksa Kebijakan Payroll: wilayah, periode, standar upah, plafon BPJS, tarif, kalender libur dan tabel pajak. Kebijakan contoh **belum diverifikasi**, sehingga perhitungan sengaja diblokir sampai konfigurasi diverifikasi.
5. Payroll menghitung gaji dari rekap tervalidasi. SPV meninjau rincian lalu mengirim permintaan persetujuan kepada Owner.
6. Owner menyetujui dan mengunci payroll atau mengembalikannya beserta catatan revisi.
7. Payroll mencatat referensi pembayaran lalu menerbitkan slip. Payroll mengunduh PDF untuk didistribusikan melalui mekanisme perusahaan; akun Karyawan tetap menggunakan tiga menu utama.
8. Staff HRD/Legal mengekspor data pemerintah, melakukan pelaporan melalui kanal instansi secara manual, lalu menyimpan tanggal, nomor referensi dan bukti lapor privat.
9. Staff HRD/Legal mengelola Lowongan dan Kandidat & interview, serta Laporan legalitas (dokumen, progres, penanggung jawab, kendala, tindak lanjut, masa berlaku, tenggat, bukti). Laporan legalitas dapat diekspor PDF/Excel; SPV dan Owner dapat membaca.
10. SPV menetapkan indikator KPI per jabatan. Manager menyiapkan snapshot target per karyawan/periode dengan bobot total 100%, mengisi realisasi dan bukti, lalu mengajukan verifikasi SPV. Skor dihitung otomatis dan hasil final terkunci. Nilai lama dipertahankan sebagai Historis. KPI belum otomatis menghasilkan bonus.

## Manual penggunaan setelah revisi

Panduan lengkap berisi 14 bab, gambar layar, langkah tiap role, contoh perhitungan gaji/KPI, serta penyelesaian kendala:

- [Manual Word yang dapat diedit](docs/Manual-Book-PeopleOS-Revisi.docx)
- [Versi PDF](docs/Manual-Book-PeopleOS-Revisi.pdf)
- [Pratinjau HTML](docs/Manual-Book-PeopleOS-Revisi.html)

Periode penggajian saat ini tanggal 1 sampai akhir bulan. Rekap otomatis menggunakan data dalam aplikasi; belum ada koneksi fingerprint atau periode potong khusus. Pembuatan master indikator jabatan dan pemetaan nama atasan tetap menjadi tugas operasional HRD. Migrasi mempertahankan persetujuan cuti lama dengan penanda historis. Cadangan sebelum migrasi tersimpan privat pada `storage/app/backups`.

Jalankan `php tests/run.php` untuk pemeriksaan integrasi dalam transaksi yang di-rollback. `node tests/browser-review.mjs` memeriksa role dan tampilan pada server lokal port 8000 serta memperbarui gambar layar. `python .tools/build_manual.py` membangun ulang Word/HTML dari naskah panduan; `node .tools/print_manual.mjs` membuat PDF.

## Perhitungan dan batas konfigurasi

- Penghasilan rutin, gaji pokok, tunjangan tetap, makan dan transport disimpan per karyawan. Penghasilan rutin diprorata berdasarkan hari kerja ketika karyawan masuk atau keluar di tengah bulan.
- Kalender saat ini menggunakan **Senin–Jumat**, jam masuk/pulang mengikuti shift, dan tanggal libur dikonfigurasi per kebijakan. Absensi pulang dapat menyelesaikan sesi masuk dari hari sebelumnya dengan durasi maksimal 24 jam. Rekap HRD dapat mengoreksi waktu beserta alasan yang tercatat.
- Lembur memerlukan persetujuan satu tanggal. Pengali hari kerja dan tabel bertingkat hari istirahat dapat dikonfigurasi.
- THR menggunakan masa kerja bulan penuh, dibagi 12 untuk masa kerja 1–11 bulan, dan satu bulan upah untuk minimal 12 bulan; basisnya gaji pokok dan tunjangan tetap. Di Penyesuaian pilih THR dan isi multiplier, biasanya **1**. Satu THR per karyawan per tahun dicegah duplikasinya.
- Bonus, insentif, kasbon dan potongan lain memakai nilai rupiah. Potongan terlambat per menit dan alpa per hari dikonfigurasi pada kebijakan.
- BPJS memisahkan porsi karyawan dan perusahaan, termasuk batas upah Kesehatan dan JP. Kontribusi perusahaan tidak mengurangi gaji bersih. Plafon JP dan UMP/UMK contoh harus diperbarui sesuai wilayah dan periode.
- PPh 21 mendukung **pegawai dalam negeri bergaji bulanan**: TER A/B/C pada masa biasa dan rekonsiliasi progresif Pasal 17 pada Desember atau bulan keluar. Bruto pajak memasukkan kontribusi perusahaan Kesehatan, JKK dan JKM. Rekonsiliasi mengurangi biaya jabatan, JHT/JP karyawan dan PTKP; selisih negatif menjadi pengembalian pajak pada slip. PTKP tahun berjalan mengikuti snapshot payroll terbit pertama. Rekonsiliasi mensyaratkan riwayat payroll terbit lengkap sejak bulan mulai bekerja dalam tahun tersebut. Penggabungan bukti potong dari perusahaan sebelumnya dan skema wajib pajak khusus belum disediakan.
- Tabel tarif JSON berisi pasangan **batas atas kumulatif** dan **tarif desimal**. Contoh `0.01` berarti 1%. Baris terakhir tabel pajak menggunakan batas `999999999999`. Versi kebijakan tidak boleh tumpang tindih. Kebijakan harus mencakup seluruh bulan penggajian.
- Rekap tervalidasi harus dibuka kembali sebelum koreksi absensi atau pengajuan. Perubahan penyesuaian pada draft membatalkan hasil hitung lama. Hasil final menyimpan snapshot rincian karyawan dan kebijakan; satu periode serta satu item per karyawan dilindungi unique constraint. Transaksi dan kunci baris dipakai pada tahapan payroll dan inputnya.
- Tarif contoh merujuk [panduan DJP PPh 21](https://static.pajak.go.id/download/kalkulator/Buku_PPh2126_Release_20240108.pdf), [program BPJS Ketenagakerjaan](https://www.bpjsketenagakerjaan.go.id/landing-pages/pu), dan Permenaker 6/2016 untuk THR. Status verifikasi adalah konfirmasi internal perusahaan atas ketentuan dan periode yang dipilih.

## Pengingat dan keamanan

`php artisan hris:remind` membuat notifikasi internal untuk kontrak/dokumen yang berakhir dalam 30 hari dan pelaporan pemerintah yang jatuh tempo dalam 14 hari, termasuk yang lewat tenggat. Pengingat identik tidak diduplikasi pada hari yang sama. Laravel Scheduler menjadwalkannya pukul 08.00 WIB. Untuk otomatisasi, jalankan `php artisan schedule:run` setiap menit melalui cron atau Windows Task Scheduler, atau gunakan `php artisan schedule:work` selama pengembangan.

Dokumen disimpan di `storage/app/private`, tanpa symlink publik. Unduhan memeriksa role dan lingkup karyawan. Akses tulis, login dan unduhan dicatat dalam audit log. Login dan perubahan password memiliki rate limit, input divalidasi, form memakai CSRF, password di-hash, serta session database dienkripsi. SPV dapat mengelola akun operasional; akun Owner/SPV serta role pimpinan tidak dapat diubah atau dibuat ulang melalui form tersebut.

## Instalasi baru dengan MySQL

PHP 8.2+ dengan ekstensi PDO MySQL, mbstring, intl, DOM, GD dan ZIP; Composer; Node.js; MySQL 8+ atau MariaDB yang kompatibel.

```bash
composer install --no-dev
npm ci
cp .env.example .env
php artisan key:generate
```

Buat database `hrdd`, lalu sesuaikan `.env` dengan host/port MySQL Anda. Default proyek menggunakan `DB_CONNECTION=mysql`, root dan password kosong sebagaimana kebutuhan lokal.

```bash
php artisan migrate --seed --force
npm run build
php artisan serve
```

Untuk lingkungan operasional gunakan kredensial database tersendiri, HTTPS, `APP_ENV=production` dan `APP_DEBUG=false`, cadangan database serta dokumen privat, dan ganti akun contoh. Web root harus menunjuk ke direktori `public`.

## Upload ke hosting melalui GitHub

Folder `public/build` ikut disimpan di GitHub sehingga hosting tidak perlu menjalankan Node.js. Setiap mengubah CSS/JavaScript, jalankan `npm run build` di komputer lalu commit hasil build bersama perubahan sumbernya. `.env` dan semua varian rahasianya tetap diabaikan Git; hanya `.env.example` dan `.env.production.example` yang dibagikan.

1. Upload/push proyek ke GitHub, lalu clone atau unduh ke hosting. Folder `vendor` tidak ikut Git; jalankan `composer install --no-dev --optimize-autoloader` di hosting atau siapkan folder tersebut sebelum upload manual.
2. Arahkan document root domain ke folder `public` proyek dan aktifkan HTTPS. Pastikan `storage` dan `bootstrap/cache` dapat ditulis oleh PHP.
3. Untuk instalasi baru, salin `.env.production.example` menjadi `.env`, isi `APP_URL`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, serta `DB_PASSWORD` dari panel hosting. Jalankan `php artisan key:generate --force` sekali setelah `.env` tersedia.
4. Jika memindahkan aplikasi beserta data lama, gunakan `APP_KEY` dari `.env` lama, sesuaikan pengaturan production/domain/database mengikuti contoh production, lalu pindahkan database dan isi `storage/app` melalui jalur privat. Pertahankan key tersebut agar data terenkripsi tetap dapat dibaca.
5. Setelah database siap, jalankan perintah berikut di direktori proyek:

```bash
php artisan config:clear
php artisan migrate --force
php artisan config:cache
php artisan view:cache
```

Seeder pada proyek ini membuat akun dan data contoh. Untuk instalasi demo yang memang memerlukan data contoh, jalankan `php artisan db:seed --force` secara terpisah dan ganti password akun sebelum dipakai. Jika mengimpor database operasional, cukup jalankan migrasi tanpa seeder.

Atur cron hosting setiap menit untuk menjalankan `php /path/proyek/artisan schedule:run`. Build yang diunggah harus mencakup `public/build/manifest.json` dan folder `public/build/assets`; jangan unggah file `public/hot` dari server development.

## Struktur inti

- `config/modules.php`: definisi field, form dan validasi modul administrasi.
- `app/Support/Access.php`: matriks enam role dan lingkup bawahan/pribadi.
- `app/Http/Controllers`: autentikasi, CRUD administrasi, dashboard, absensi, pengajuan, payroll dan laporan.
- `app/Services/PayrollService.php`: validasi rekap dan formula payroll.
- `app/Models`: model karyawan, organisasi dan payroll; `Record` menangani tabel administrasi sederhana.
- `database/migrations` dan `database/seeders`: struktur dan akun/data contoh.
- `resources/views`: Blade responsif dan template PDF.

Revisi diperiksa melalui 62 pemeriksaan integrasi (transaksi di-rollback), 11 pemeriksaan browser, build aset, dan kompilasi Blade. Pemeriksaan mencakup cuti dua tahap, pembatalan/penolakan, larangan persetujuan oleh Payroll, laporan legalitas PDF/Excel, rumus dan snapshot KPI, penguncian hasil, serta payroll sampai PDF slip. Skrip tersedia pada direktori `tests`.
