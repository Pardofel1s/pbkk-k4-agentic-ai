<?php

namespace Database\Factories;

use App\Models\ArtexGraphNode;
use App\Models\ArtexMission;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ArtexGraphNode>
 */
class ArtexGraphNodeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'artex_mission_id' => ArtexMission::factory(),
            'graph_type' => ArtexGraphNode::GRAPH_ASSET,
            'node_key' => 'endpoint:'.fake()->unique()->slug(2),
            'kind' => 'endpoint',
            'label' => 'http://localhost:8000/',
            'status' => 'discovered',
            'severity' => null,
            'metadata' => [],
        ];
    }
}
