<?php

use App\Jobs\RunScan;
use App\Models\Finding;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\User;
use Database\Seeders\RolesAndAdminSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Volt\Volt;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/*
 * Upgrades a database that looks like the one on main (33db897): its own SQLite
 * file, outside the test transaction, so the migration runs as it does for real.
 */

const LAST_MAIN_MIGRATION = '2026_12_13_000001_create_allowed_hosts_table.php';

beforeEach(function () {
    $this->previousConnection = config('database.default');
    $this->file = tempnam(sys_get_temp_dir(), 'upgrade');

    config(['database.connections.upgrade' => [...config('database.connections.sqlite'), 'database' => $this->file]]);
    DB::setDefaultConnection('upgrade');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $old = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path) => basename($path) <= LAST_MAIN_MIGRATION));
    Artisan::call('migrate', ['--database' => 'upgrade', '--path' => $old, '--realpath' => true, '--force' => true]);
});

afterEach(function () {
    DB::setDefaultConnection($this->previousConnection);
    DB::purge('upgrade');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    @unlink($this->file);
});

/** @param list<string> $tools */
function oldProfile(string $name, string $type, array $tools): int
{
    return DB::table('scan_profiles')->insertGetId(['nama' => $name, 'tipe' => $type, 'pengaturan' => json_encode(['tools' => $tools])]);
}

function oldUser(string $role): User
{
    $user = User::factory()->create(['password' => Hash::make('rahasia-lama')]);

    return $user->assignRole(Role::findByName($role, 'web'));
}

/**
 * Rows as main stored them: an analyst ran the scans on a client's target.
 *
 * @return array<string, mixed>
 */
function mainData(): array
{
    foreach (['scans.run', 'chat.use', 'targets.create', 'targets.view-any'] as $permission) {
        Permission::findOrCreate($permission, 'web');
    }
    Role::findOrCreate('admin', 'web');
    Role::findOrCreate('client', 'web')->givePermissionTo('targets.create');
    Role::findOrCreate('analyst', 'web')->givePermissionTo('scans.run', 'chat.use', 'targets.view-any');

    $analyst = oldUser('analyst');
    $client = oldUser('client');

    $builtins = [
        oldProfile('Baseline Web', 'quick', ['check_security_headers', 'check_cookie_flags']),
        oldProfile('Web Lengkap', 'full', ['check_security_headers', 'check_cookie_flags', 'check_csrf_token', 'test_reflected_xss', 'check_sensitive_files', 'check_cors', 'check_info_disclosure', 'check_tls']),
        oldProfile('Konfigurasi Server', 'quick', ['check_sensitive_files', 'check_cors', 'check_info_disclosure', 'check_tls']),
        oldProfile('Port Discovery', 'quick', ['scan_open_ports']),
    ];
    $custom = oldProfile('Profil Tim', 'quick', ['check_cors']);
    // Same name as a built-in, other tools: someone's own profile.
    $lookalike = oldProfile('Baseline Web', 'quick', ['check_tls']);

    $target = DB::table('targets')->insertGetId(['user_id' => $client->id, 'nama' => 'Target lama', 'base_url' => 'http://localhost:8000',
        'lingkungan' => 'staging', 'status_verifikasi' => 'verified', 'created_at' => now(), 'updated_at' => now()]);
    $scan = fn (int $profile) => DB::table('scans')->insertGetId(['target_id' => $target, 'scan_profile_id' => $profile,
        'status' => Scan::COMPLETED, 'progress' => 100, 'created_at' => now(), 'updated_at' => now()]);
    $builtinScan = $scan($builtins[0]);
    $customScan = $scan($custom);

    $type = DB::table('vulnerability_types')->insertGetId(['nama' => 'CSP', 'kode_cwe' => 'CWE-693', 'kategori_owasp' => 'A05',
        'deskripsi' => 'x', 'rekomendasi' => 'x']);
    $finding = fn (int $scanId) => DB::table('findings')->insertGetId(['scan_id' => $scanId, 'vulnerability_type_id' => $type,
        'severity' => 'medium', 'url_terdampak' => 'http://localhost:8000', 'status' => Finding::OPEN, 'created_at' => now(), 'updated_at' => now()]);

    return compact('analyst', 'client', 'builtins', 'custom', 'lookalike', 'target', 'builtinScan', 'customScan')
        + ['builtinFinding' => $finding($builtinScan), 'customFinding' => $finding($customScan)];
}

function upgrade(): void
{
    Artisan::call('migrate', ['--database' => 'upgrade', '--force' => true]);
    test()->seed(RolesAndAdminSeeder::class);
    test()->seed(RolesAndAdminSeeder::class);
}

it('upgrades a database from main without losing data or copying the built-in profiles', function () {
    $old = mainData();
    $counts = fn () => collect(['users', 'targets', 'scans', 'findings'])->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->all();
    $before = $counts();

    upgrade();

    expect($counts())->toBe([...$before, 'users' => $before['users'] + 1]) // the seeded admin
        ->and(ScanProfile::query()->where('is_builtin', true)->orderBy('id')->pluck('id')->all())->toBe($old['builtins'])
        ->and(ScanProfile::query()->count())->toBe(6)
        ->and(ScanProfile::query()->whereIn('id', [$old['custom'], $old['lookalike']])->where('is_builtin', false)->whereNull('user_id')->count())->toBe(2)
        ->and($old['analyst']->fresh()->getRoleNames()->all())->toBe(['client'])
        ->and(Hash::check('rahasia-lama', $old['analyst']->fresh()->password))->toBeTrue()
        ->and(Scan::query()->find($old['builtinScan'])->scan_profile_id)->toBe($old['builtins'][0]);
});

it('keeps a private profile private even when it copies a built-in one', function () {
    $old = mainData();
    upgrade();

    $private = $old['client']->fresh()->scanProfiles()->create(['nama' => 'Port Discovery', 'tipe' => 'quick',
        'pengaturan' => ['tools' => ['scan_open_ports']]]);
    test()->seed(RolesAndAdminSeeder::class);

    expect($private->fresh()->is_builtin)->toBeFalse()
        ->and(ScanProfile::query()->where('is_builtin', true)->count())->toBe(4);
});

it('lets the target owner re-test an old scan that used a built-in profile', function () {
    $old = mainData();
    upgrade();
    Bus::fake();
    $this->actingAs($old['client']->fresh());

    Volt::test('pages.workspace', ['area' => 'scans', 'record' => (string) $old['builtinScan']])
        ->assertSee('Baseline Web')->assertSee('Re-test')->call('retryScan')->assertHasNoErrors();
    Volt::test('pages.workspace', ['area' => 'findings', 'record' => (string) $old['builtinFinding']])
        ->call('retestFinding')->assertHasNoErrors();

    expect(Scan::query()->where('retest_of_id', $old['builtinScan'])->where('status', Scan::QUEUED)->count())->toBe(2);
    Bus::assertDispatchedTimes(RunScan::class, 2);
});

it('shows the owner an old custom profile and why that scan cannot be re-tested', function () {
    $old = mainData();
    upgrade();
    Bus::fake();
    $client = $old['client']->fresh();
    $this->actingAs($client);

    Volt::test('pages.workspace', ['area' => 'scans', 'record' => (string) $old['customScan']])
        ->assertSee('Profil Tim')->assertSee(ScanProfile::NOT_REUSABLE)->assertDontSee('wire:click="retryScan"', false)
        ->set('tab', 'config')->assertSee('check_cors')
        ->call('retryScan')->assertHasErrors('scan');
    Volt::test('pages.workspace', ['area' => 'findings', 'record' => (string) $old['customFinding']])
        ->assertSee(ScanProfile::NOT_REUSABLE)->call('retestFinding')->assertHasErrors('scan');
    Volt::test('pages.workspace', ['area' => 'scan-profiles'])->assertDontSee('Profil Tim');

    Bus::assertNothingDispatched();

    // Someone else still gets 403, not the explanation.
    $this->actingAs(User::factory()->create()->assignRole('client'));
    Volt::test('pages.workspace', ['area' => 'scans', 'record' => (string) $old['customScan']])->assertForbidden();
});
