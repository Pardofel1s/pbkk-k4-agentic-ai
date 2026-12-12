<?php

namespace Database\Seeders;

use App\Models\Target;
use App\Models\Tool;
use App\Models\User;
use App\Services\Scan\FindingRules;
use App\Tools\ToolRegistry;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Logins, the scan catalogue and the team's own test targets. Scans, findings
     * and reports are not seeded: they come from running real scans.
     */
    public function run(): void
    {
        $this->call(RolesAndAdminSeeder::class);

        // Dev logins (password: "password"); the admin comes from ADMIN_* in .env.
        $client = User::factory()->create(['name' => 'Client PT XXX', 'email' => 'client@example.com'])->assignRole('client');

        foreach (app(ToolRegistry::class)->all() as $tool) {
            Tool::query()->firstOrCreate(['nama' => $tool->name()], ['deskripsi' => $tool->description(), 'status' => true]);
        }

        $rules = app(FindingRules::class);
        foreach (array_keys(FindingRules::TYPES) as $slug) {
            $rules->type($slug);
        }

        // Team-owned deployments we may test; their hosts must also be active in the allowlist.
        // The local app is seeded last so /agent picks it as the default target.
        foreach ([
            'SchemaCrypt' => 'https://sch-schemacrypt.vercel.app',
            'Cloudflare Tunnel App' => 'https://female-dat-economy-characteristics.trycloudflare.com',
            'Jejaksa Local' => 'http://localhost:8000',
        ] as $nama => $baseUrl) {
            Target::factory()->for($client)->create([
                'nama' => $nama,
                'base_url' => $baseUrl,
                'lingkungan' => 'staging',
                'status_verifikasi' => Target::VERIFIED,
            ]);
        }
    }
}
