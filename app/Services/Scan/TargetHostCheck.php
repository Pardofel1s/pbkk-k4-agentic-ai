<?php

namespace App\Services\Scan;

use App\Models\AllowedHost;

/**
 * Early, readable version of the host rule TargetScope enforces on every request:
 * a target may only be created or scanned while the host of its base_url is active
 * in the allowlist (docs/rbac.md). TargetScope still decides each individual request.
 */
class TargetHostCheck
{
    /**
     * Why the host of a base URL may not be tested, or null when it may.
     */
    public function rejectionReason(string $baseUrl): ?string
    {
        $host = strtolower(trim((string) parse_url($baseUrl, PHP_URL_HOST), '[]'));

        if ($host === '') {
            return 'Alamat target tidak memiliki host yang valid.';
        }

        $allowedHost = AllowedHost::query()->where('host', $host)->first();
        $desktop = (bool) config('nativephp-internal.running', false);

        if ($allowedHost === null) {
            return $desktop
                ? "Host {$host} belum ada di whitelist. Centang konfirmasi kepemilikan saat menyimpan target untuk mengaktifkannya."
                : "Host {$host} belum ada di whitelist. Minta Admin menambahkannya dulu.";
        }

        if (! $allowedHost->is_active) {
            return $desktop
                ? "Host {$host} ada di whitelist tetapi sedang dinonaktifkan. Aktifkan kembali di halaman Pengaturan."
                : "Host {$host} ada di whitelist tetapi sedang dinonaktifkan Admin. Minta Admin mengaktifkannya dulu.";
        }

        return null;
    }
}
