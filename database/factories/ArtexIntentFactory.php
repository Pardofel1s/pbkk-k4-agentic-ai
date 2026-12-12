<?php

namespace Database\Factories;

use App\Models\ArtexIntent;
use App\Models\ArtexMission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArtexIntent>
 */
class ArtexIntentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'artex_mission_id' => ArtexMission::factory(),
            'cycle' => 1,
            'title' => 'Audit HTTP security headers',
            'pillar' => 'VA',
            'tool_name' => 'check_security_headers',
            'target_url' => 'http://localhost:8000',
            'arguments' => ['url' => 'http://localhost:8000'],
            'rationale' => 'Memeriksa header keamanan baseline pada halaman utama.',
            'priority' => 90,
            'status' => ArtexIntent::PENDING,
        ];
    }
}
