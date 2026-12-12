<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'artex_mission_id',
    'source_node_id',
    'target_node_id',
    'relation',
])]
class ArtexGraphEdge extends Model
{
    /**
     * @return BelongsTo<ArtexMission, $this>
     */
    public function mission(): BelongsTo
    {
        return $this->belongsTo(ArtexMission::class, 'artex_mission_id');
    }

    /**
     * @return BelongsTo<ArtexGraphNode, $this>
     */
    public function source(): BelongsTo
    {
        return $this->belongsTo(ArtexGraphNode::class, 'source_node_id');
    }

    /**
     * @return BelongsTo<ArtexGraphNode, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(ArtexGraphNode::class, 'target_node_id');
    }
}
