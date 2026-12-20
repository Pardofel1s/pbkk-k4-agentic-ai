# Desain RBAC (Spatie Laravel Permission)

Dokumen ini mencatat izin yang berlaku. Rancangan portal dan progres tim ada di [handoff proyek](handoff.md).

> Jangan tertukar: *nasabah / mitra / admin* di [`rancangan.md`](rancangan.md) adalah user **aplikasi target PT XXX**. Mereka disimpan sebagai akun uji di `target_test_accounts.label_role`, **bukan** role Spatie. RBAC di dokumen ini mengatur siapa yang memakai **aplikasi DAST kita**.

## Role

| Role | Siapa | Cara akun dibuat |
|---|---|---|
| `admin` | Pengelola vendor DAST | **Hanya** `RolesAndAdminSeeder` (kredensial dari `.env`). Tidak ada UI untuk membuat/menaikkan admin. |
| `client` | Perwakilan klien (mis. PT XXX) | Register publik Breeze → otomatis `client`. |

## Alur target

```
client / admin daftar target ──> host base_url aktif di whitelist ──> langsung verified
                             └──> host tidak ada atau nonaktif ──> ditolak dengan alasan jelas
```

- Scan hanya boleh dijalankan ke target `verified` **dan** host-nya masih aktif di whitelist (rem etis: tidak ada pengujian ke sistem tanpa izin). `StartScan` menolak dengan alasan jelas, dan `RunScan` mengecek ulang kalau host dikeluarkan saat scan menunggu di antrean.
- Tidak ada verifikasi manual. Kolom `status_verifikasi` tetap ada, tetapi target baru selalu `verified` (`CreateTarget`). `RolesAndAdminSeeder` mengubah target lama berstatus `pending` menjadi `verified`; target `rejected` dibiarkan.
- `targets.user_id` = pemilik target (client, atau admin untuk target internal).
- Pemilik boleh mengedit, menambah akun uji, dan menghapus target miliknya, apa pun statusnya. Client lain tetap ditolak (403). Kalau `base_url` diubah, host barunya dicek ke whitelist lagi. Setelah target punya riwayat scan, `base_url` dan scope tidak bisa diubah agar scan dan laporan lama tetap sesuai; nama dan lingkungan tetap bisa diubah. Admin boleh mengubah atau menghapus target apa pun dengan aturan yang sama.

## Permission

Kode **hanya mengecek permission** (`can('scans.run')`, middleware `can:`), tidak pernah nama role. Ganti hak akses = ubah seeder, bukan kode.

| Permission | Admin | Client |
|---|:-:|:-:|
| `users.manage`: kelola pengguna, katalog tool dan whitelist | ✓ | |
| `targets.create`: host harus di whitelist, target langsung verified | ✓ | ✓ |
| `targets.verify` (kini hanya hak mengubah atau menghapus target mana pun), `targets.view-any` | ✓ | |
| `scans.run`: scan ke target terverifikasi dengan host di whitelist | | ✓ milik sendiri |
| `chat.use`: agent `/agent` dan API chat | | ✓ milik sendiri |
| `findings.manage`, `reports.generate`, `profiles.create` | | ✓ milik sendiri |
| `reports.view` | ✓ | ✓ milik sendiri |
| `certificates.issue` | ✓ | |
| `comments.create` | | ✓ milik sendiri |

*Separation of duties:* admin mengelola whitelist host (batas pengujian) tapi tidak ikut menjalankan scan/chat, dan tidak bisa membaca isi chat Client (izin `chat.view-any` sudah dicabut; `RolesAndAdminSeeder` memakai `syncPermissions`, jadi database lama ikut tercabut saat seeder berjalan).

## Akses Client

| Data | client |
|---|---|
| Target, scope rules, akun uji miliknya | lihat (edit/hapus hanya saat belum verified) |
| Scan miliknya | jalankan, batalkan, re-test (target terverifikasi dengan host di whitelist); lihat status, progres, aktivitas tool dan detail eksekusi |
| Temuan miliknya | lihat dan tinjau status |
| Laporan dan sertifikat | buat laporan dari scan miliknya yang selesai, lihat dan unduh hasil miliknya |
| Komentar di finding / report miliknya | tulis & hapus komentar sendiri |
| Sesi chat | buat, kirim pesan, lihat riwayat miliknya |
| Profil scan | buat profil pribadi. Lihat profil bawaan dan profil miliknya |

## Kepemilikan → Policy

Spatie tidak tahu "milik sendiri". Aturan kepemilikan ada di **Policy** Laravel yang menggabungkan permission + pemilik. Semua turunan target dicek lewat target induknya:

```
Finding / Report / Certificate ──> Scan ──> Target ──> user_id === $user->id
Comment ──> commentable (Finding | Report) ──> ... ──> Target
```

Policy: `TargetPolicy`, `ScanPolicy`, `FindingPolicy`, `ReportPolicy`, `CertificatePolicy`, `CommentPolicy`, `ChatSessionPolicy`. Akses ke data milik orang lain → 403/404. Profil memakai `ScanProfile::visibleTo()`. Job scan mengecek ulang akses target dan profil sebelum bekerja.

## Perubahan skema: `comments` (polymorphic)

```
comments: id, user_id (FK cascade), commentable_type, commentable_id, isi (text), timestamps
```

- `morphs('commentable')`; `Finding` dan `Report` punya `comments()` (`morphMany`), `User` punya `comments()`.
- Tidak ada edit komentar (thread = catatan audit). Hapus hanya komentar sendiri.
- `commentable_id` tidak bisa diberi FK → komentar dibersihkan di level model saat `Finding` / `Report` dihapus, termasuk saat terhapus berantai dari `Target` / `Scan` (cascade database tidak memicu event model). Wajib ada test-nya.
- `scan_profiles.user_id` menandai profil pribadi. `is_builtin` menandai profil bawaan. Saat upgrade, 4 profil bawaan lama diakui sebagai bawaan. Profil lama buatan sendiri disimpan tanpa pemilik dan dikeluarkan dari pilihan; pemilik target hanya bisa melihatnya lewat scan miliknya.

## Seeder & admin di aplikasi desktop

- `RolesAndAdminSeeder` menyiapkan role, permission, 1 admin, mengubah target lama berstatus `pending` menjadi `verified`, dan memanggil `AllowedHostSeeder`. Seeder host mengimpor nilai awal `LLM_TOOL_ALLOWED_HOSTS` melalui `firstOrCreate`, sehingga host yang sudah dinonaktifkan tetap nonaktif.
- Seeder tersebut memindahkan akun role Analyst lama ke Client dan menghapus role lama. Seeder yang sama juga menyiapkan profil bawaan.
- `DatabaseSeeder` — memanggil `RolesAndAdminSeeder`, lalu data dummy (development saja).
- Kredensial admin dari `.env`: `ADMIN_EMAIL`, `ADMIN_PASSWORD`. Di mode web, kalau `ADMIN_PASSWORD` kosong, seeder gagal dengan pesan jelas (tidak ada password default di kode).
- `.exe` NativePHP: migration jalan otomatis, seeder **tidak** → `NativeAppServiceProvider::boot()` memanggil `RolesAndAdminSeeder` setiap app menyala. Mode desktop adalah aplikasi single-user: tidak ada akun Admin yang dibuat (`ADMIN_PASSWORD` boleh kosong), `AutoLoginDesktopUser` masuk sebagai **Pengguna Lokal** (`local@jejaksa.app`, role `client`), dan kontrol lokal (Pengaturan LLM, katalog tool, whitelist host, serta konfirmasi kepemilikan target) tersedia lewat workspace desktop. Portal Admin Filament `/admin/login` hanya untuk mode web.
- Di Katalog tool, izin `users.manage` (web) atau `chat.use` di mode desktop diperlukan untuk menambah host atau mengubah statusnya. `TargetScope` memeriksa entri aktif di database setiap kali memeriksa URL.

## Pembagian kerja

**BE-1 (@Pardofel1s)**
- [x] Migration + model + factory `Comment`
- [x] `RolesAndAdminSeeder`, `HasRoles` di `User`, `ADMIN_EMAIL` / `ADMIN_PASSWORD` di `.env.example`
- [x] Policy di atas (auto-discovery Laravel, tanpa registrasi manual) + `UserPolicy`
- [x] Action class: `CreateTarget` (semua target langsung verified, host dicek ke whitelist). `VerifyTarget` dihapus
- [x] Route + middleware `can:`
- [x] Satu baris di area FE (minta review @shzirley): `assignRole('client')` di `livewire/pages/auth/register.blade.php`, panggil seeder di `NativeAppServiceProvider::boot()`
- [x] Test: tiap role diizinkan/ditolak, IDOR antar client, pemilik bisa edit/hapus target, alamat & scope tetap setelah ada riwayat scan, register = client, pembersihan komentar

**FE (@shzirley)** — halaman Volt memanggil `$this->authorize(...)` + action class BE-1; menu disembunyikan dengan `@can`
- [ ] Target: daftar dan form (client & admin). Halaman verifikasi dihapus
- [x] Kelola user: daftar user untuk Admin
- [x] Detail scan, temuan, dan laporan untuk pemilik, termasuk review dan komentar
- [ ] Navigasi per role (`@can`)

**BE-2 (@build-zaidana)**
- [x] Agent loop & tool hanya jalan untuk user dengan `chat.use` / `scans.run`, dan hanya ke target `verified`

## Cara pakai untuk FE / BE-2

Akun dev setelah `php artisan migrate:fresh --seed` adalah `client@example.com` dengan password lokal `password`. Admin dari `ADMIN_EMAIL` / `ADMIN_PASSWORD` di `.env`.

**Route baru** — controller biasa: `auth` + `can:` (contoh `chat-sessions.show` di `routes/web.php`). Halaman Volt full-page: `auth` di route, lalu `authorize()` di `mount()`:

```php
// routes/web.php
Volt::route('targets/{target}', 'targets.show')->middleware('auth')->name('targets.show');

// resources/views/livewire/targets/show.blade.php
public function mount(Target $target): void
{
    $this->authorize('view', $target);
    $this->target = $target;
}
```

**Di komponen Volt / Livewire:**

```php
// Daftar: jangan Target::all() — pakai scope yang sudah memfilter per user
Target::visibleTo(auth()->user())->latest()->get();

// Cek sebelum aksi (403 kalau ditolak)
$this->authorize('update', $target);               // edit target, scope rules, akun uji
$this->authorize('create', [Report::class, $scan]);
$this->authorize('create', [Comment::class, $finding]);

// Aksi yang punya aturan khusus: panggil action class (validasi + otorisasi sudah di dalam)
app(CreateTarget::class)->handle(auth()->user(), $this->only(['nama', 'base_url', 'lingkungan']));
app(IssueCertificate::class)->handle(auth()->user(), $retestScan); // ValidationException['scan'] kalau syarat belum terpenuhi
```

**Di Blade:** `@can('targets.create') ... @endcan`, `@can('view', $report) ... @endcan`.

- `status_verifikasi` **tidak fillable** — jangan set lewat `update()` / `create()`; hanya lewat `CreateTarget` (selalu `verified`).
- Komentar: `$finding->comments()->make(['isi' => $isi])->user()->associate(auth()->user())->save()` setelah `authorize('create', [Comment::class, $finding])`. Hapus: `authorize('delete', $comment)`.
- Kepemilikan dicek lewat query (`User::ownsTarget()`, `User::ownsScan()`), jadi aman dipakai di dalam loop meski `preventLazyLoading()` aktif.
- BE-2: policy scan memeriksa permission, pemilik target, dan status verifikasi. Pemeriksaan host aktif tetap di `TargetScope`. `StartScan` dan `RunScan` juga mengecek host lewat `TargetHostCheck` supaya penolakannya jelas.

## Sertifikat

Sertifikat terbit **otomatis**: `RunScan` memanggil `IssueCertificate::issueWhenQualified()` setelah re-test selesai, jadi Client tidak butuh Admin. Admin tetap bisa menerbitkannya lewat `IssueCertificate::handle()` (`certificates.issue`). Sertifikat hanya terbit kalau:

1. scan adalah **re-test** (`retest_of_id` terisi),
2. statusnya `completed` (`Scan::COMPLETED`),
3. **tidak ada finding `open`** di scan re-test itu (finding di scan awal tidak dihitung),
4. scan itu belum punya sertifikat (satu sertifikat per scan),
5. **khusus jalur otomatis:** semua tool di profil scan berhasil dijalankan (`tool_calls` berstatus `success` dan keluarannya lolos `FindingRules::checked()`). Tool yang dimatikan, host tak terjangkau, atau profil tanpa tool berarti tidak ada sertifikat.

Nomor: `CERT-<tahun>-<id scan 5 digit>`, berlaku 1 tahun (`due_date`). Pemilik target bisa melihatnya lewat `CertificatePolicy`.
