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
    'sync_to_findings',
    'status',
    'current_cycle',
    'max_cycles',
    'token_budget',
    'tokens_used',
    'deny_paths',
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
            'sync_to_findings' => 'boolean',
            'current_cycle' => 'integer',
            'max_cycles' => 'integer',
            'token_budget' => 'integer',
            'tokens_used' => 'integer',
            'deny_paths' => 'array',
            'progress' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::QUEUED, self::PLANNING, self::AWAITING_APPROVAL, self::RUNNING], true);
    }

    public function isTokenBudgetExceeded(): bool
    {
        return $this->token_budget > 0 && $this->tokens_used >= $this->token_budget;
    }

    /**
     * Check whether a URL's path matches any configured deny-path prefix on this mission.
     */
    public function matchesDenyPath(string $url): ?string
    {
        $paths = is_array($this->deny_paths) ? $this->deny_paths : [];

        if ($paths === []) {
            return null;
        }

        $urlPath = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: '/'));

        foreach ($paths as $rule) {
            $prefix = strtolower(trim((string) $rule));

            if ($prefix === '') {
                continue;
            }

            if (! str_starts_with($prefix, '/')) {
                $prefix = '/'.$prefix;
            }

            if ($urlPath === $prefix || str_starts_with($urlPath, rtrim($prefix, '/').'/')) {
                return $prefix;
            }
        }

        return null;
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
