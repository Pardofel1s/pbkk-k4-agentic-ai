<?php

namespace App\Models;

use Database\Factories\ArtexIntentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'artex_mission_id',
    'tool_call_id',
    'cycle',
    'title',
    'pillar',
    'tool_name',
    'target_url',
    'arguments',
    'rationale',
    'priority',
    'status',
    'worker_name',
    'duration_ms',
    'result_summary',
    'error_msg',
    'started_at',
    'finished_at',
])]
class ArtexIntent extends Model
{
    /** @use HasFactory<ArtexIntentFactory> */
    use HasFactory;

    public const PENDING = 'pending';

    public const CLAIMED = 'claimed';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cycle' => 'integer',
            'priority' => 'integer',
            'duration_ms' => 'integer',
            'arguments' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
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
     * @return BelongsTo<ToolCall, $this>
     */
    public function toolCall(): BelongsTo
    {
        return $this->belongsTo(ToolCall::class);
    }
}
