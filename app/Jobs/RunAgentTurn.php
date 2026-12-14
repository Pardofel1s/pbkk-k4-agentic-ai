<?php

namespace App\Jobs;

use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\Target;
use App\Models\User;
use App\Services\Agent\AgentLoop;
use App\Services\Agent\StartAgentTurn;
use App\Tools\ToolContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Runs one agent turn in the background, so a slow LLM never blocks the UI.
 *
 * Not retried ($tries = 1): LLM and tool calls are not idempotent, and a retry
 * would run every tool again. Keep the queue's retry_after above $timeout
 * (DB_QUEUE_RETRY_AFTER in .env), or a second worker picks up a running job,
 * and config('llm.turn_timeout') below it, so the turn ends on its own.
 */
class RunAgentTurn implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public int $chatSessionId,
        public int $userId,
        public int $targetId,
        public ?int $scanId = null,
        public ?string $lockOwner = null,
        public bool $requireApproval = false,
        public bool $executeApprovedPlan = false,
    ) {
    }

    /**
     * Permissions and the target's status are checked again here, because
     * they may have changed since the turn was queued. However the turn ends,
     * the session's lock (taken by StartAgentTurn) is released.
     */
    public function handle(AgentLoop $loop, StartAgentTurn $gate): void
    {
        try {
            $this->runTurn($loop, $gate);
        } finally {
            $this->releaseLock();
        }
    }

    private function runTurn(AgentLoop $loop, StartAgentTurn $gate): void
    {
        $session = ChatSession::query()->find($this->chatSessionId);

        if ($session === null) {
            return;
        }

        $user = User::query()->find($this->userId);
        $target = Target::query()->find($this->targetId);
        $scan = $this->scanId === null ? null : Scan::query()->find($this->scanId);

        if ($user === null || $target === null || ! $gate->allows($user, $session, $target, $scan)) {
            $session->chatMessages()->create([
                'role' => 'assistant',
                'isi' => 'Permintaan tidak dijalankan: izin akses atau status target sudah berubah.',
            ]);

            return;
        }

        $context = new ToolContext($user, $target, $scan);

        if ($this->executeApprovedPlan) {
            $loop->runApprovedPlan($session, $context);

            return;
        }

        $loop->run($session, $context, $this->requireApproval);
    }

    /**
     * Leave a message in the chat so the UI does not wait forever, and free
     * the session (handle()'s finally does not run when a worker is killed).
     */
    public function failed(?Throwable $exception): void
    {
        ChatSession::query()->find($this->chatSessionId)?->chatMessages()->create([
            'role' => 'assistant',
            'isi' => 'Maaf, agent gagal menyelesaikan permintaan ini. Coba lagi beberapa saat lagi.',
        ]);

        $this->releaseLock();
    }

    private function releaseLock(): void
    {
        if ($this->lockOwner !== null) {
            Cache::restoreLock(StartAgentTurn::lockName($this->chatSessionId), $this->lockOwner)->release();
        }
    }
}
