<?php

namespace App\Models;

use Database\Factories\ChatSessionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['target_id', 'judul', 'model_llm', 'pending_plan', 'deny_paths'])]
class ChatSession extends Model
{
    /** @use HasFactory<ChatSessionFactory> */
    use HasFactory;

    /**
     * @var list<string>
     */
    public const DEFAULT_DENY_PATHS = ['/logout', '/delete', '/transfer'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pending_plan' => 'array',
            'deny_paths' => 'array',
        ];
    }

    public function hasPendingPlan(): bool
    {
        return is_array($this->pending_plan)
            && ($this->pending_plan['status'] ?? null) === 'awaiting_approval'
            && ! empty($this->pending_plan['steps']);
    }

    /**
     * Normalized deny-path prefixes active for this session.
     *
     * @return list<string>
     */
    public function activeDenyPaths(): array
    {
        $paths = is_array($this->deny_paths) ? $this->deny_paths : self::DEFAULT_DENY_PATHS;
        $clean = [];

        foreach ($paths as $rule) {
            $prefix = strtolower(trim((string) $rule));

            if ($prefix === '') {
                continue;
            }

            if (! str_starts_with($prefix, '/')) {
                $prefix = '/'.$prefix;
            }

            $clean[] = $prefix;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Check whether a URL's path matches any deny-path prefix configured on this session.
     */
    public function matchesDenyPath(string $url): ?string
    {
        $paths = $this->activeDenyPaths();

        if ($paths === []) {
            return null;
        }

        $urlPath = strtolower((string) (parse_url($url, PHP_URL_PATH) ?: '/'));

        foreach ($paths as $prefix) {
            if ($urlPath === $prefix || str_starts_with($urlPath, rtrim($prefix, '/').'/')) {
                return $prefix;
            }
        }

        return null;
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
     * @return HasMany<ChatMessage, $this>
     */
    public function chatMessages(): HasMany
    {
        return $this->hasMany(ChatMessage::class);
    }

    /**
     * @return HasMany<Scan, $this>
     */
    public function scans(): HasMany
    {
        return $this->hasMany(Scan::class, 'chat_session_id');
    }
}
