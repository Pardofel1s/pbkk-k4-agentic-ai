# Handoff Jejaksa: progress, rancangan, dan panduan

Terakhir diperbarui: 13 Desember 2026. Perbarui bagian **Progress** setiap kali satu tugas selesai.

## 1. Tujuan

Jejaksa tetap memakai fitur dan mesin scan yang sudah ada. Dari ARTEX kita hanya mengambil **alur kerjanya**: satu pengujian diikuti dari satu tempat, dari target sampai laporan.

Syarat PBKK yang harus tetap terpenuhi:

- Demo UAS dari aplikasi desktop NativePHP, bukan browser (Pertemuan 16 hlm. 25).
- Prompt memicu pemanggilan tool dan hasilnya muncul di UI (Pertemuan 16 hlm. 25 dan 27). Dosen memberi 1 prompt acak (Pertemuan 15 hlm. 42).
- Spatie RBAC, CRUD, pencarian, queue, PSR-12, dan minimal 5 tes (Pertemuan 16 hlm. 26).
- Dashboard admin dengan minimal 3 statistik, memakai AdminLTE atau Filament (Pertemuan 10 hlm. 40).

## 2. Rancangan

### Peran

| | Client | Admin |
|---|---|---|
| Login | `/login`, bisa daftar sendiri | `/admin/login`, akun dibuat lewat seeder |
| Isi | Target, sesi AI, scan, profil scan, temuan, laporan, uji ulang, sertifikat, lihat katalog tool | Dashboard analytics, katalog tool, whitelist host |
| Batas | Hanya data miliknya | Mengatur batas Jejaksa, tidak menjalankan scan atau chat |

Rancangan memakai dua role. Kode selalu mengecek **permission**, bukan nama role.

### Alur Client

```text
Masukkan URL → Host ada di whitelist?
                 ├─ Tidak → ditolak dengan alasan jelas
                 └─ Ya → Sesi → AI usulkan rencana → Client setujui
                          → Scan berjalan → Temuan → Laporan
                          → Uji ulang → Sertifikat
```

Satu sesi terhubung ke satu target dan bisa berisi beberapa scan, termasuk uji ulang.

### Keputusan yang sudah final

1. Tidak ada verifikasi target oleh Admin dan tidak ada file kode unik. Pagarnya adalah whitelist host.
2. Whitelist cocok persis per host, dikelola Admin, dan tersimpan di tabel `allowed_hosts`.
3. Portal Admin memakai **Filament 4**. Versi 5 butuh Livewire 4, sedangkan proyek memakai Livewire 3. Livewire perlu naik ke 3.8.12.
4. Tampilan Client tetap memakai desain Jejaksa.
5. Portal Client dan Admin berada di satu aplikasi dan satu database, tanpa subdomain.

### Usulan yang belum diputuskan

- Temuan yang ditandai "salah deteksi" oleh Client tetap tercantum di sertifikat beserta alasannya.
- Dari PR #24 diambil tampilan, langkah persetujuan, dan daftar path terlarang. Mesin planner dan graf ditunda. Perlu dibahas dengan BE-2.

## 3. Progress

### Tahap 0: rapikan PR

- [x] PR #25 whitelist host sudah di `main` (commit `33db897`), 243 tes lulus di CI.
- [x] PR #10 dan #12 ditutup karena isinya sudah ada di `main`.
- [x] Filament 4 dipilih untuk portal Admin.
- [ ] PR #24 (ARTEX) dibahas dengan BE-2.

### Tahap 1: dua peran, Client langsung scan

- [ ] **1.1 Dikerjakan sebagian di branch lokal.** Role lama dipindahkan ke Client dan akses lintas akun dibatasi. Pemberian izin scan dan agent otomatis ke role Client belum dikerjakan.
- [ ] 1.2 Hapus verifikasi target; host di luar whitelist ditolak saat target dibuat dan saat scan. (BE-1, FE)
- [ ] 1.3 Uji ulang hanya menutup temuan kalau tool pemeriksanya berhasil jalan. (BE-2)
- [ ] 1.4 Sertifikat terbit otomatis untuk Client kalau syaratnya terpenuhi. (BE-1, FE)

Tahap ini selesai kalau Client bisa dari URL sampai sertifikat tanpa Admin, dan tidak bisa membuka data Client lain.

### Tahap 2: portal Admin

- [ ] 2.1 Pasang Filament 4 di `/admin` dengan login terpisah. Cek build desktop setelahnya. (BE-1, FE)
- [ ] 2.2 Pindahkan katalog tool dan whitelist ke portal Admin. (FE)
- [ ] 2.3 Analytics: total pengguna, target, scan, temuan terbuka; scan per hari; temuan per tingkat bahaya; pemakaian dan kegagalan tool. Hanya angka gabungan, tanpa isi chat Client. (BE-1, FE)

### Tahap 3: satu sesi ala ARTEX

- [ ] 3.1 Hubungkan `chat_sessions` ke satu target, dan `scans` ke sesi. (BE-1)
- [ ] 3.2 AI mengusulkan rencana, Client menyetujui sebelum tool jalan. (BE-2)
- [ ] 3.3 Satu layar: riwayat di kiri, chat di tengah, tab Progres, Temuan, dan Laporan. (FE)
- [ ] 3.4 Wizard lama menjadi pilihan "Scan cepat". (FE)

### Tahap 4: desktop dan demo

- [ ] 4.1 Build percobaan `.exe`, dikerjakan paralel dengan tahap 1. (FE)
- [ ] 4.2 Tes `.exe` di laptop kedua: login, scan, chat AI. (Semua)
- [ ] 4.3 Siapkan Ollama sebagai AI cadangan. (BE-2)
- [ ] 4.4 Screenshot Debugbar tanpa N+1, video demo, dan latihan prompt acak. (Semua)

## 4. Tugas 1.1: role dan kepemilikan data

**Target rancangan:** Client mengerjakan pengujian dan mengakses data miliknya. Implementasi lokal menghapus role lama dan memisahkan kepemilikan. Izin scan dan agent otomatis belum diberikan ke role bawaan.

Aturan yang harus berlaku:

- `RolesAndAdminSeeder` hanya berisi `admin` dan `client`. Client menerima izin untuk membuat profil pribadi, meninjau temuan, membuat laporan, dan memakai chat teks API.
- Akun Analyst lama menjadi Client dan role lamanya hilang. Aman dijalankan berulang karena seeder jalan setiap aplikasi desktop dibuka.
- `ScanPolicy::create` dan `update`, serta `FindingPolicy::update`, mengecek kepemilikan target. Saat ini ketiganya hanya mengecek permission.
- Pilihan target di `/agent` hanya berisi target milik pengguna. Saat ini semua target `verified` muncul.
- Jejak tool (`executions` dan tab Aktivitas tool) bisa dibuka pemilik scan. Saat ini syaratnya `targets.view-any`.
- `scan_profiles` belum punya pemilik. Profil bawaan terlihat semua orang, profil buatan Client hanya terlihat dan bisa dipakai pembuatnya, termasuk kalau ID-nya dikirim langsung.
- Job di queue tetap mengecek izin ulang.
- Form pendaftaran Analyst dihapus.

Sementara tetap seperti sekarang, karena ada tugasnya sendiri: verifikasi target oleh Admin (1.2), penerbitan sertifikat oleh Admin (1.4), dan letak katalog tool (2.2).

Tes wajib: Client A ditolak untuk target, scan, temuan, laporan, sesi, jejak tool, dan profil milik Client B, termasuk lewat aksi Livewire langsung; Admin tidak bisa scan atau chat; migrasi akun Analyst lama aman dijalankan dua kali.

## 5. Panduan kerja

### Setup

Butuh PHP 8.4.1+ (Laravel Herd paling mudah), Composer, dan Node.js 22.12+.

```bash
composer run setup
# isi ADMIN_PASSWORD di .env
php artisan db:seed
composer run dev
```

Setelah menarik `main` terbaru ke instalasi lama:

```bash
composer install
npm ci
npm run build
php artisan migrate
php artisan db:seed --class=RolesAndAdminSeeder
```

Tanpa queue worker, scan tertahan di antrean dan AI tidak menjawab. `composer run dev` sudah menjalankannya.

### Upgrade tugas 1.1

- Jalankan `php artisan migrate` dan `php artisan db:seed --class=RolesAndAdminSeeder`. Akun lama berganti role dengan ID, login, dan data yang sama. Seeder boleh dijalankan ulang.
- Profil lama tidak mencatat pemilik. Baris lama dipertahankan untuk referensi scan, tapi tidak bisa dipilih atau dipakai ulang. Seeder membuat ulang profil bawaan sebagai entri terpisah. Client dapat membuat profil pengganti dari Katalog profil.
- Untuk demo baru gunakan `DEMO_CLIENT_PASSWORD`. Konfigurasi masih membaca `DEMO_ANALYST_PASSWORD` jika variabel baru kosong. Akun demo lama tetap memakai email dan kata sandi lamanya. Instalasi baru membuat `client-demo@example.test`.
- Aksi Livewire dan job harus mengecek kepemilikan di server. Pakai `ScanProfile::visibleTo($user)` untuk daftar profil dan pemilihan ID. Client dapat memakai API chat teks, meninjau temuan dan membuat laporan miliknya. Role bawaan tidak mendapat izin scan atau agent otomatis.

### Pembagian file

| Area | Pemilik |
|---|---|
| `resources/`, `app/Livewire/`, `config/nativephp.php` | FE, @shzirley |
| `database/`, `app/Models/`, `app/Http/`, `routes/` | BE-1, @Pardofel1s |
| `app/Services/`, `app/Tools/`, `app/Jobs/`, `config/llm.php` | BE-2, @build-zaidana |

Kabari pemiliknya sebelum push kalau file mereka ikut berubah.

### Langkah tiap tugas

1. `git fetch`, lalu buat branch dari `origin/main`, misalnya `feat/be1-nama-tugas`.
2. Kerjakan satu tugas saja beserta tesnya. Kode dalam bahasa Inggris, teks UI dalam bahasa Indonesia.
3. Jalankan `npm run build`, `composer test`, dan `vendor/bin/pint --test`.
4. Perbarui dokumen ini, dan `docs/rbac.md` atau ERD kalau ikut berubah.
5. Buat PR. Merge setelah CI hijau.

### Jangan dilanggar

- Jangan commit ke `main`, dan jangan commit `.env`, key, atau password.
- Scan hanya ke host milik tim yang aktif di whitelist.
- Tes memakai `Http::fake()`, tidak menghubungi AI atau target sungguhan.
- Dependency baru harus disepakati dulu. Filament 4 sudah disetujui; aturan stack di `.ai/guidelines/team.md` perlu ikut diperbarui saat dipasang.

### Baca juga

- `README.md`: setup lengkap, konfigurasi AI, dan arsitektur.
- `docs/rbac.md`: izin saat ini.
- `docs/rancangan.md`: studi kasus DAST.

## 6. Yang perlu diwaspadai

- **Uji ulang bisa salah lulus.** `RunScan::closeFixedFindings` menganggap temuan sudah diperbaiki walaupun tool-nya gagal atau dimatikan. Diperbaiki di 1.3, wajib sebelum 1.4.
- **PR #24 masih memakai role lama** dan menampilkan semua target `verified`. Perlu disesuaikan setelah 1.1 masuk.
- **Tombol Batalkan di PR #24** bisa tertimpa kalau ditekan saat AI masih menyusun rencana. Ditemukan dari membaca kode, belum dicoba langsung.
- **PR #24 bisa bentrok** dengan pekerjaan chat W12 yang masih di branch terpisah, menurut catatan PR-nya.
- **Aplikasi desktop belum pernah dikonfirmasi jalan** dari hasil build Windows. Ini risiko terbesar untuk UAS.
- Update desktop pada instalasi lama perlu menaikkan `NATIVEPHP_APP_VERSION` supaya migrasi jalan.
