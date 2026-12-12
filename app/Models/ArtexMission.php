<?php

namespace App\Models;

use Database\Factories\ArtexMissionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'user_id',
    'target_id',
    'scan_id',
    'objective',
    'model_llm',
    'require_approval',
    'status',
    'current_cycle',
    'max_cycles',
    'progress',
    'summary',
    'error_msg',
    'started_at',
    'finished_at',
])]
class ArtexMission extends Model
{
    /** @use HasFactory<ArtexMissionFactory> */
    use HasFactory;

    public const QUEUED = 'queued';

    public const PLANNING = 'planning';

    public const AWAITING_APPROVAL = 'awaiting_approval';

    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'require_approval' => 'boolean',
            'current_cycle' => 'integer',
            'max_cycles' => 'integer',
            'progress' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::PLANNING, self::AWAITING_APPROVAL, self::RUNNING], true);
    }

    /**
     * Missions a user may list: auditors with chat.view-any see all, analysts see their own.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->can('chat.view-any')) {
            $query->whereBelongsTo($user);
        }
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Target, $this>
     */
    public function target(): BelongsTo
    {
        return $this->belongsTo(Target::class);
    }

    /**
     * @return BelongsTo<Scan, $this>
     */
    public function scan(): BelongsTo
    {
        return $this->belongsTo(Scan::class);
    }

    /**
     * @return HasMany<ArtexIntent, $this>
     */
    public function intents(): HasMany
    {
        return $this->hasMany(ArtexIntent::class);
    }

    /**
     * @return HasMany<ArtexGraphNode, $this>
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(ArtexGraphNode::class);
    }

    /**
     * @return HasMany<ArtexGraphEdge, $this>
     */
    public function edges(): HasMany
    {
        return $this->hasMany(ArtexGraphEdge::class);
    }
}
