<?php

namespace App\Services\Agent;

use App\Actions\StartScan;
use App\Jobs\RunAgentTurn;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\User;
use App\Tools\ToolRegistry;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Entry point for the chat UI: binds a session to one target, saves the user's
 * prompt, queues the agent, and starts approved scan plans strictly through
 * StartScan.
 *
 * A session runs one turn at a time: a cache lock is taken here and released
 * by RunAgentTurn when the turn ends, so a second prompt cannot make the tools
 * run twice against the target.
 */
class StartAgentTurn
{
    /**
     * Longer than RunAgentTurn::$timeout, so the lock outlives a running turn,
     * but it still expires if no worker ever picks the job up.
     */
    public const LOCK_SECONDS = 660;

    public function __construct(
        private readonly StartScan $startScan,
        private readonly ToolRegistry $tools,
    ) {
    }

    public function handle(
        User $user,
        ChatSession $session,
        Target $target,
        string $prompt,
        ?Scan $scan = null,
        bool $requireApproval = false,
    ): ChatMessage {
        Gate::forUser($user)->authorize('update', $session);
        Gate::forUser($user)->authorize('create', [Scan::class, $target]);

        if ($session->target_id !== null && $session->target_id !== $target->id) {
            throw ValidationException::withMessages([
                'target' => 'Sesi ini sudah terikat ke target lain. Buat sesi baru untuk menguji target berbeda.',
            ]);
        }

        if ($scan !== null && $scan->target_id !== $target->id) {
            throw new AuthorizationException('This scan does not belong to the target.');
        }

        Validator::make(['prompt' => $prompt], [
            'prompt' => ['required', 'string', 'max:4000'],
        ])->validate();

        $lock = Cache::lock(self::lockName($session->id), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'prompt' => 'Agent masih memproses pesan sebelumnya. Tunggu jawabannya dulu.',
            ]);
        }

        try {
            self::clearCancel($session);

            if ($session->target_id === null) {
                $session->update(['target_id' => $target->id]);
            }

            if ($scan !== null && $scan->chat_session_id === null) {
                Scan::query()
                    ->whereKey($scan->id)
                    ->whereNull('chat_session_id')
                    ->update(['chat_session_id' => $session->id]);
            }

            $message = $session->chatMessages()->create(['role' => 'user', 'isi' => $prompt]);

            RunAgentTurn::dispatch(
                $session->id,
                $user->id,
                $target->id,
                $scan?->id,
                $lock->owner(),
                $requireApproval,
                false,
            );
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }

        return $message;
    }

    /**
     * Approve a proposed AI plan on a session, start a real Scan via StartScan
     * for the approved tools, link that scan to the session, and queue the agent
     * turn to complete execution & summarize results.
     *
     * @param  list<string>|null  $approvedStepIds
     */
    public function approvePlan(User $user, ChatSession $session, ?array $approvedStepIds = null): ?Scan
    {
        Gate::forUser($user)->authorize('update', $session);

        $target = $session->target;

        if ($target === null) {
            throw ValidationException::withMessages([
                'target' => 'Sesi ini belum terhubung ke target yang valid.',
            ]);
        }

        Gate::forUser($user)->authorize('create', [Scan::class, $target]);

        if (! $session->hasPendingPlan()) {
            throw ValidationException::withMessages([
                'plan' => 'Tidak ada rencana pemeriksaan yang menunggu persetujuan.',
            ]);
        }

        $lock = Cache::lock(self::lockName($session->id), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'plan' => 'Agent masih memproses permintaan sebelumnya. Tunggu sebentar.',
            ]);
        }

        try {
            self::clearCancel($session);

            $plan = $session->pending_plan;
            $registeredTools = array_keys($this->tools->all());
            $steps = [];
            $approvedToolNames = [];
            $runSteps = [];

            foreach ($plan['steps'] as $step) {
                $stepId = (string) ($step['id'] ?? '');
                $toolName = (string) ($step['tool_name'] ?? '');
                $url = (string) ($step['arguments']['url'] ?? $step['url'] ?? $target->base_url);
                $denied = $session->matchesDenyPath($url);
                $isApproved = $approvedStepIds === null
                    ? (bool) ($step['approved'] ?? true)
                    : in_array($stepId, $approvedStepIds, true);

                if ($denied !== null) {
                    $step['denied_by_path'] = $denied;
                }

                $step['approved'] = $isApproved;
                $steps[] = $step;

                if ($isApproved && $denied === null && in_array($toolName, $registeredTools, true)) {
                    $approvedToolNames[] = $toolName;
                    // Each step keeps its own arguments, so two steps of one tool on different URLs both run.
                    $arguments = is_array($step['arguments'] ?? null) ? $step['arguments'] : [];
                    $runSteps[] = ['tool' => $toolName, 'arguments' => ['url' => $url] + $arguments];
                }
            }

            $approvedToolNames = array_values(array_unique($approvedToolNames));

            $plan['status'] = 'approved';
            $plan['steps'] = $steps;
            $session->update(['pending_plan' => $plan]);

            $summary = fn (?Scan $scan): RunAgentTurn => new RunAgentTurn(
                $session->id,
                $user->id,
                $target->id,
                $scan?->id,
                $lock->owner(),
                false,
                true,
            );

            $scan = null;

            if ($approvedToolNames === []) {
                dispatch($summary(null));
            } else {
                // The tools run once, in RunScan; the agent's summary is chained after it.
                $profile = $this->resolvePlanProfile($user, $approvedToolNames);
                $scan = $this->startScan->handle($user, $target, $profile->id, steps: $runSteps, then: function (Scan $scan) use ($session, $summary): RunAgentTurn {
                    Scan::query()->whereKey($scan->id)->update(['chat_session_id' => $session->id]);

                    return $summary($scan);
                });
            }
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }

        return $scan;
    }

    /**
     * Cancel an in-flight AI turn or active scan on this session so an AI call
     * that is currently planning cannot save a plan or start tools afterwards.
     */
    public function cancel(User $user, ChatSession $session): void
    {
        Gate::forUser($user)->authorize('update', $session);

        Cache::put(self::cancelKey($session->id), true, self::LOCK_SECONDS);

        $session->update(['pending_plan' => null]);

        Scan::query()
            ->where('chat_session_id', $session->id)
            ->whereIn('status', [Scan::QUEUED, Scan::RUNNING])
            ->update([
                'status' => Scan::CANCELLED,
                'finished_at' => now(),
            ]);
    }

    public static function isCancelled(ChatSession $session): bool
    {
        return (bool) Cache::get(self::cancelKey($session->id), false);
    }

    public static function clearCancel(ChatSession $session): void
    {
        Cache::forget(self::cancelKey($session->id));
    }

    public static function cancelKey(int $chatSessionId): string
    {
        return "agent-turn:cancelled:{$chatSessionId}";
    }

    /**
     * Reject a proposed AI plan so no tool or scan runs.
     */
    public function rejectPlan(User $user, ChatSession $session): void
    {
        Gate::forUser($user)->authorize('update', $session);

        if (! $session->hasPendingPlan()) {
            return;
        }

        $session->update(['pending_plan' => null]);
        $session->chatMessages()->create([
            'role' => 'assistant',
            'isi' => 'Rencana pemeriksaan dibatalkan oleh pengguna. Tidak ada tool yang dijalankan.',
        ]);
    }

    /**
     * Launch a scan or re-test linked directly to this chat session via StartScan.
     */
    public function startSessionScan(
        User $user,
        ChatSession $session,
        int $profileId,
        ?int $accountId = null,
        ?Scan $retestOf = null,
    ): Scan {
        Gate::forUser($user)->authorize('update', $session);

        $target = $session->target;

        if ($target === null) {
            throw ValidationException::withMessages([
                'target' => 'Pilih target sesi terlebih dahulu sebelum memulai scan.',
            ]);
        }

        $scan = $this->startScan->handle($user, $target, $profileId, $accountId, $retestOf);

        Scan::query()
            ->whereKey($scan->id)
            ->update(['chat_session_id' => $session->id]);

        return $scan->fresh();
    }

    /**
     * The same rules as handle(), as a yes/no for the queued job.
     */
    public function allows(User $user, ChatSession $session, Target $target, ?Scan $scan = null): bool
    {
        return Gate::forUser($user)->allows('update', $session)
            && Gate::forUser($user)->allows('create', [Scan::class, $target])
            && ($session->target_id === null || $session->target_id === $target->id)
            && ($scan === null || $scan->target_id === $target->id);
    }

    /**
     * Whether a turn is still running (or queued) for this session, e.g. to
     * disable the send button in the chat UI.
     */
    public static function isBusy(ChatSession $session): bool
    {
        $lock = Cache::lock(self::lockName($session->id), self::LOCK_SECONDS);

        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }

    public static function lockName(int $chatSessionId): string
    {
        return "agent-turn:{$chatSessionId}";
    }

    /**
     * Reuse or create a user-owned ScanProfile matching the exact approved tools
     * so every scan still flows through StartScan::handle().
     *
     * @param  list<string>  $tools
     */
    private function resolvePlanProfile(User $user, array $tools): ScanProfile
    {
        sort($tools);

        $existing = $user->scanProfiles()
            ->where('tipe', 'quick')
            ->get()
            ->first(function (ScanProfile $profile) use ($tools): bool {
                $profileTools = $profile->pengaturan['tools'] ?? [];

                if (! is_array($profileTools)) {
                    return false;
                }

                sort($profileTools);

                return $profileTools === $tools;
            });

        if ($existing !== null) {
            return $existing;
        }

        $label = count($tools) === 1 ? $tools[0] : count($tools).' tool';

        return $user->scanProfiles()->create([
            'nama' => 'Rencana AI ('.$label.')',
            'tipe' => 'quick',
            'deskripsi' => 'Profil otomatis dari rencana pemeriksaan AI yang disetujui.',
            'pengaturan' => ['tools' => $tools],
        ]);
    }
}
