<?php

namespace Database\Seeders;

use App\Models\ScanProfile;
use Illuminate\Database\Seeder;

class ScanProfileSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['Baseline Web', 'quick', 'Header keamanan dan atribut cookie. Cepat dan aman untuk pemeriksaan awal.', ['check_security_headers', 'check_cookie_flags']],
            ['Web Lengkap', 'full', 'Baseline, token CSRF, reflected XSS, file sensitif, CORS, kebocoran info, dan TLS.', ['check_security_headers', 'check_cookie_flags', 'check_csrf_token', 'test_reflected_xss', 'check_sensitive_files', 'check_cors', 'check_info_disclosure', 'check_tls']],
            ['Konfigurasi Server', 'quick', 'File sensitif yang terbuka, CORS, header versi/halaman debug, dan TLS (OWASP WSTG CONF/INFO/ERRH/CRYP/CLNT).', ['check_sensitive_files', 'check_cors', 'check_info_disclosure', 'check_tls']],
            ['Port Discovery', 'quick', 'Pemetaan port TCP umum dengan nmap (nmap harus terpasang di server).', ['scan_open_ports']],
        ] as [$nama, $tipe, $deskripsi, $tools]) {
            ScanProfile::query()->firstOrCreate(['nama' => $nama, 'is_builtin' => true], ['tipe' => $tipe, 'deskripsi' => $deskripsi, 'pengaturan' => ['tools' => $tools]]);
        }
    }
}
