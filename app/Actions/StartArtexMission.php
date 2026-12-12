<?php

namespace App\Actions;

use App\Jobs\RunArtexMission;
use App\Models\ArtexMission;
use App\Models\Target;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Entry point for launching or resuming an ARTEX multi-agent DAST mission.
 *
 * Enforces RBAC (ArtexMissionPolicy::create -> chat.use + scans.run + verified target),
 * validates mission parameters, takes a per-target lock so two autonomous missions
 * never hammer the same target concurrently, and queues RunArtexMission.
 */
class StartArtexMission
{
    public const LOCK_SECONDS = 660;

    public function handle(
        User $user,
        Target $target,
        string $objective,
        int $maxCycles = 2,
        bool $requireApproval = false,
        ?string $modelLlm = null,
    ): ArtexMission {
        Gate::forUser($user)->authorize('create', [ArtexMission::class, $target]);

        Validator::make(
            [
                'objective' => $objective,
                'max_cycles' => $maxCycles,
                'model_llm' => $modelLlm,
            ],
            [
                'objective' => ['required', 'string', 'min:5', 'max:1000'],
                'max_cycles' => ['required', 'integer', 'min:1', 'max:3'],
                'model_llm' => ['nullable', 'string', 'max:120'],
            ],
            [
                'objective.required' => 'Objektif misi ARTEX wajib diisi.',
                'objective.min' => 'Objektif misi minimal 5 karakter.',
                'objective.max' => 'Objektif misi maksimal 1000 karakter.',
            ],
        )->validate();

        $lock = Cache::lock(self::lockName($target->id), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'objective' => 'Masih ada misi ARTEX yang berjalan pada target ini. Tunggu selesai atau batalkan dulu.',
            ]);
        }

        try {
            $mission = ArtexMission::query()->create([
                'user_id' => $user->id,
                'target_id' => $target->id,
                'objective' => trim($objective),
                'model_llm' => $modelLlm ?: config('llm.model'),
                'require_approval' => $requireApproval,
                'status' => ArtexMission::QUEUED,
                'current_cycle' => 0,
                'max_cycles' => $maxCycles,
                'progress' => 0,
            ]);

            RunArtexMission::dispatch($mission->id, $user->id, false, $lock->owner());
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }

        return $mission;
    }

    /**
     * Resume a mission paused in AWAITING_APPROVAL after human review of planned intents.
     */
    public function approve(User $user, ArtexMission $mission): ArtexMission
    {
        Gate::forUser($user)->authorize('update', $mission);
        Gate::forUser($user)->authorize('create', [ArtexMission::class, $mission->target]);

        if ($mission->status !== ArtexMission::AWAITING_APPROVAL) {
            throw ValidationException::withMessages([
                'mission' => 'Misi ini tidak sedang menunggu persetujuan.',
            ]);
        }

        $lock = Cache::lock(self::lockName($mission->target_id), self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw ValidationException::withMessages([
                'mission' => 'Masih ada misi ARTEX aktif lain pada target ini.',
            ]);
        }

        try {
            $mission->update(['status' => ArtexMission::RUNNING]);
            RunArtexMission::dispatch($mission->id, $user->id, true, $lock->owner());
        } catch (Throwable $e) {
            $lock->release();

            throw $e;
        }

        return $mission->fresh();
    }

    public function allows(User $user, ArtexMission $mission): bool
    {
        return Gate::forUser($user)->allows('update', $mission)
            && Gate::forUser($user)->allows('create', [ArtexMission::class, $mission->target]);
    }

    public static function lockName(int $targetId): string
    {
        return "artex-mission:target:{$targetId}";
    }
}
