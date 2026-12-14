<?php

namespace App\Policies;

use App\Models\Target;
use App\Models\User;

class TargetPolicy
{
    /**
     * Staff see every target, clients only their own (list with Target::visibleTo()).
     */
    public function viewAny(User $user): bool
    {
        return $user->can('targets.view-any') || $user->can('targets.create');
    }

    public function view(User $user, Target $target): bool
    {
        return $user->can('targets.view-any') || $target->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return $user->can('targets.create');
    }

    /**
     * Covers the target's scope rules and test accounts too.
     * Owners may edit their own targets; a new base_url still has to pass the host allowlist
     * (saveTarget), and the address/scope of a target with scan history stays fixed there.
     */
    public function update(User $user, Target $target): bool
    {
        if ($user->can('targets.verify')) {
            return true;
        }

        return $user->can('targets.create') && $target->user_id === $user->id;
    }

    public function delete(User $user, Target $target): bool
    {
        return $this->update($user, $target);
    }
}
