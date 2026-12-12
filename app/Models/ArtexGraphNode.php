<?php

namespace App\Models;

use Database\Factories\ArtexGraphNodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'artex_mission_id',
    'graph_type',
    'node_key',
    'kind',
    'label',
    'status',
    'severity',
    'metadata',
])]
class ArtexGraphNode extends Model
{
    /** @use HasFactory<ArtexGraphNodeFactory> */
    use HasFactory;

    public const GRAPH_ASSET = 'asset';

    public const GRAPH_EXPLORATION = 'exploration';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    /**
     * @return BelongsTo<ArtexMission, $this>
     */
    public function mission(): BelongsTo
    {
        return $this->belongsTo(ArtexMission::class, 'artex_mission_id');
    }

    /**
     * @return HasMany<ArtexGraphEdge, $this>
     */
    public function outgoingEdges(): HasMany
    {
        return $this->hasMany(ArtexGraphEdge::class, 'source_node_id');
    }

    /**
     * @return HasMany<ArtexGraphEdge, $this>
     */
    public function incomingEdges(): HasMany
    {
        return $this->hasMany(ArtexGraphEdge::class, 'target_node_id');
    }
}
