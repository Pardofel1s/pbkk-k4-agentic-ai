<?php

namespace App\Policies;

use App\Models\ChatSession;
use App\Models\User;

class ChatSessionPolicy
{
    /**
     * Only the owner may read a session. Admins cannot read client chats.
     */
    public function view(User $user, ChatSession $chatSession): bool
    {
        return $chatSession->user_id === $user->id;
    }

    public function create(User $user): bool
    {
        return $user->can('chat.use');
    }

    /**
     * Sending messages to the agent.
     */
    public function update(User $user, ChatSession $chatSession): bool
    {
        return $chatSession->user_id === $user->id && $user->can('chat.use');
    }
}
