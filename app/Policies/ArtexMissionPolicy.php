<?php

namespace App\Policies;

use App\Models\ArtexMission;
use App\Models\Scan;
use App\Models\Target;
use App\Models\User;

class ArtexMissionPolicy
{
    /**
     * Analysts who can use the AI assistant and admins auditing sessions may open ARTEX.
     */
    public function viewAny(User $user): bool
    {
        return $user->can('chat.use') || $user->can('chat.view-any');
    }

    /**
     * Admins may audit any mission (read-only); otherwise owner only.
     */
    public function view(User $user, ArtexMission $artexMission): bool
    {
        return $artexMission->user_id === $user->id || $user->can('chat.view-any');
    }

    /**
     * Launching a mission requires both AI chat and scan permissions, and when a
     * target is supplied it must be verified (enforced by ScanPolicy::create).
     */
    public function create(User $user, ?Target $target = null): bool
    {
        if (! $user->can('chat.use') || ! $user->can('scans.run')) {
            return false;
        }

        return $target === null || $user->can('create', [Scan::class, $target]);
    }

    /**
     * Updating/cancelling an active mission is restricted to its analyst owner.
     */
    public function update(User $user, ArtexMission $artexMission): bool
    {
        return $artexMission->user_id === $user->id && $user->can('chat.use');
    }
}
