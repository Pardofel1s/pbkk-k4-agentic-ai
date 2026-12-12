<?php

namespace Database\Seeders;

use App\Models\Target;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PresentationDemoSeeder extends Seeder
{
    public const CLIENT_EMAIL = 'client-demo@example.test';

    public function run(): void
    {
        if (! app()->environment('local', 'testing') || ! config('demo.enabled')) {
            throw new RuntimeException('Enable JEJAKSA_DEMO in a local environment before seeding presentation data.');
        }

        $password = config('demo.client_password');
        if (blank($password)) {
            throw new RuntimeException('Set DEMO_CLIENT_PASSWORD before seeding presentation data.');
        }

        DB::transaction(function () use ($password): void {
            $this->call(RolesAndAdminSeeder::class);

            $client = User::query()->firstWhere('email', 'analyst-demo@example.test')
                ?? User::query()->firstOrCreate(['email' => self::CLIENT_EMAIL], [
                'name' => 'Client Demo',
                'password' => $password,
            ]);
            $client->assignRole('client');
            if (! $client->hasVerifiedEmail()) {
                $client->markEmailAsVerified();
            }

            $target = $client->targets()->firstOrNew(
                ['nama' => 'Target Demo Lokal'],
                ['base_url' => 'http://127.0.0.1', 'lingkungan' => 'uat'],
            );
            if (! $target->isVerified()) {
                $target->forceFill(['status_verifikasi' => Target::VERIFIED])->save();
            }

            $session = $client->chatSessions()->firstOrCreate(
                ['judul' => 'Contoh W12 (data seed)'],
                ['model_llm' => config('demo.default_model')],
            );

            if (! $session->chatMessages()->exists()) {
                $session->chatMessages()->createMany([
                    ['role' => 'user', 'isi' => 'Apa fungsi validasi form di Laravel?'],
                    ['role' => 'assistant', 'isi' => 'Validasi memeriksa masukan sebelum aplikasi menyimpan atau memprosesnya.'],
                ]);
            }

            $client->chatSessions()->firstOrCreate(
                ['judul' => 'Coba kirim pesan'],
                ['model_llm' => config('demo.default_model')],
            );
        });
    }
}
