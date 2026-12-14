<?php

namespace Database\Seeders;

use App\Models\Target;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles, permissions and the single admin account (see docs/rbac.md).
 * Idempotent: safe to run on every NativePHP boot.
 */
class RolesAndAdminSeeder extends Seeder
{
    /**
     * @var array<string, list<string>>
     */
    public const ROLES = [
        'admin' => [
            'users.manage',
            'targets.create',
            'targets.verify',
            'targets.view-any',
            'reports.view',
            'certificates.issue',
        ],
        'client' => [
            'targets.create',
            'scans.run',
            'chat.use',
            'findings.manage',
            'profiles.create',
            'reports.view',
            'reports.generate',
            'comments.create',
        ],
    ];

    public function run(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        foreach (collect(self::ROLES)->flatten()->unique() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        foreach (array_keys(self::ROLES) as $role) {
            Role::findOrCreate($role, 'web');
        }

        // Spatie flushes its cache on model events, which WithoutModelEvents seeders switch off.
        $registrar->forgetCachedPermissions();

        foreach (self::ROLES as $role => $permissions) {
            Role::findByName($role, 'web')->syncPermissions($permissions);
        }

        $this->migrateLegacyRole();
        $this->verifyPendingTargets();
        $registrar->forgetCachedPermissions();
        $this->seedAdmin();
        $this->call([AllowedHostSeeder::class, ScanProfileSeeder::class]);
    }

    private function migrateLegacyRole(): void
    {
        DB::transaction(function (): void {
            $legacy = Role::query()->where(['name' => 'analyst', 'guard_name' => 'web'])->first();

            if ($legacy === null) {
                return;
            }

            User::role($legacy)->eachById(fn (User $user) => $user->assignRole('client'));
            $legacy->delete();
        });
    }

    /**
     * Target verification no longer exists: the host allowlist is the gate, so targets that
     * still wait for an admin become verified. Rejected targets are left as they are.
     */
    private function verifyPendingTargets(): void
    {
        Target::query()->where('status_verifikasi', Target::PENDING)->update(['status_verifikasi' => Target::VERIFIED]);
    }

    private function seedAdmin(): void
    {
        $config = config('auth.admin');
        $admin = User::query()->firstWhere('email', $config['email']);

        if ($admin === null) {
            if (blank($config['password'])) {
                if ((bool) config('nativephp-internal.running', false)) {
                    return;
                }

                throw new RuntimeException('ADMIN_PASSWORD is empty. Set it in .env before seeding or building the app.');
            }

            $admin = User::query()->create([
                'name' => $config['name'],
                'email' => $config['email'],
                'password' => $config['password'],
            ]);
            $admin->forceFill(['email_verified_at' => now()])->save();
        }

        $admin->syncRoles('admin');
    }
}
