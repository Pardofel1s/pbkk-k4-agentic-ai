<?php

namespace Database\Factories;

use App\Models\ArtexMission;
use App\Models\Target;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArtexMission>
 */
class ArtexMissionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'target_id' => Target::factory()->state(['status_verifikasi' => Target::VERIFIED]),
            'objective' => 'Petakan permukaan aplikasi web dan audit konfigurasi keamanan OWASP WSTG.',
            'model_llm' => config('llm.model', 'qwen3:14b'),
            'status' => ArtexMission::QUEUED,
            'sync_to_findings' => true,
            'current_cycle' => 0,
            'max_cycles' => 2,
            'token_budget' => 20000,
            'tokens_used' => 0,
            'deny_paths' => ['/logout', '/delete', '/transfer'],
            'progress' => 0,
        ];
    }
}
