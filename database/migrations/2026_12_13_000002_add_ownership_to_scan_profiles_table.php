<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * The profiles DatabaseSeeder created before they had an owner or a built-in flag.
     * A snapshot of that old data, so later changes to ScanProfileSeeder do not apply here.
     *
     * @var list<array{string, string, list<string>}>
     */
    private const LEGACY_BUILTINS = [
        ['Baseline Web', 'quick', ['check_security_headers', 'check_cookie_flags']],
        ['Web Lengkap', 'full', ['check_security_headers', 'check_cookie_flags', 'check_csrf_token', 'test_reflected_xss', 'check_sensitive_files', 'check_cors', 'check_info_disclosure', 'check_tls']],
        ['Konfigurasi Server', 'quick', ['check_sensitive_files', 'check_cors', 'check_info_disclosure', 'check_tls']],
        ['Port Discovery', 'quick', ['scan_open_ports']],
    ];

    public function up(): void
    {
        Schema::table('scan_profiles', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_builtin')->default(false);
        });

        $this->markLegacyBuiltins();
    }

    public function down(): void
    {
        Schema::table('scan_profiles', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn('is_builtin');
        });
    }

    /**
     * Runs once, while every row predates ownership, so a private profile made
     * later is never promoted. Only the oldest exact match of each one counts.
     */
    private function markLegacyBuiltins(): void
    {
        foreach (self::LEGACY_BUILTINS as [$nama, $tipe, $tools]) {
            $match = DB::table('scan_profiles')->where('nama', $nama)->where('tipe', $tipe)->orderBy('id')->get()
                ->first(fn (object $profile) => (json_decode($profile->pengaturan ?? '', true)['tools'] ?? null) === $tools);

            if ($match !== null) {
                DB::table('scan_profiles')->where('id', $match->id)->update(['is_builtin' => true]);
            }
        }
    }
};
