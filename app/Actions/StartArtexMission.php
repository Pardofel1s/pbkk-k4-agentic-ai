<?php

namespace App\Actions;

use App\Jobs\RunArtexMission;
use App\Models\ArtexMission;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\User;
use App\Tools\ToolRegistry;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Entry point for launching or resuming an ARTEX multi-agent DAST mission.
 *
 * Enforces RBAC (ArtexMissionPolicy::create -> chat.use + scans.run + verified target),
 * validates mission parameters (including token budget and deny paths), optionally
 * creates a backing Scan record so discoveries sync directly into Jejaksa's `findings`
 * table, takes a per-target lock, and queues RunArtexMission.
 */
class StartArtexMission
{
    public const LOCK_SECONDS = 660;

    /**
     * @var list<string>
     */
    public const DEFAULT_DENY_PATHS = ['/logout', '/delete', '/transfer'];

    public function __construct(private readonly ToolRegistry $tools)
    {
    }

    /**
     * @param  list<string>  $denyPaths
     */
    public function handle(
        User $user,
        Target $target,
        string $objective,
        int $maxCycles = 2,
        bool $requireApproval = false,
        ?string $modelLlm = null,
        bool $syncToFindings = true,
        int $tokenBudget = 20000,
        array $denyPaths = self::DEFAULT_DENY_PATHS,
    ): ArtexMission {
        Gate::forUser($user)->authorize('create', [ArtexMission::class, $target]);

        $normalizedDenyPaths = $this->normalizeDenyPaths($denyPaths);

        Validator::make(
            [
                'objective' => $objective,
                'max_cycles' => $maxCycles,
                'model_llm' => $modelLlm,
                'token_budget' => $tokenBudget,
                'deny_paths' => $normalizedDenyPaths,
            ],
            [
                'objective' => ['required', 'string', 'min:5', 'max:1000'],
                'max_cycles' => ['required', 'integer', 'min:1', 'max:3'],
                'model_llm' => ['nullable', 'string', 'max:120'],
                'token_budget' => ['required', 'integer', 'min:1000', 'max:200000'],
                'deny_paths' => ['array', 'max:20'],
                'deny_paths.*' => ['string', 'max:120'],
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
            $scan = $syncToFindings ? $this->createBackingScan($target) : null;

            $mission = ArtexMission::query()->create([
                'user_id' => $user->id,
                'target_id' => $target->id,
                'scan_id' => $scan?->id,
                'objective' => trim($objective),
                'model_llm' => $modelLlm ?: config('llm.model'),
                'require_approval' => $requireApproval,
                'sync_to_findings' => $syncToFindings,
                'status' => ArtexMission::QUEUED,
                'current_cycle' => 0,
                'max_cycles' => $maxCycles,
                'token_budget' => $tokenBudget,
                'tokens_used' => 0,
                'deny_paths' => $normalizedDenyPaths,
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
            $updated = ArtexMission::query()
                ->whereKey($mission->id)
                ->where('status', ArtexMission::AWAITING_APPROVAL)
                ->update(['status' => ArtexMission::RUNNING]);

            if ($updated === 0) {
                throw ValidationException::withMessages([
                    'mission' => 'Misi ini sudah tidak menunggu persetujuan.',
                ]);
            }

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

    private function createBackingScan(Target $target): Scan
    {
        $profile = ScanProfile::query()->firstOrCreate(
            ['nama' => 'ARTEX Multi-Agent', 'is_builtin' => true],
            [
                'tipe' => 'full',
                'deskripsi' => 'Profil otomatis untuk misi orkestrasi Planner-Worker ARTEX.',
                'pengaturan' => ['tools' => array_keys($this->tools->all())],
                'is_builtin' => true,
            ],
        );

        return $target->scans()->create([
            'scan_profile_id' => $profile->id,
            'status' => Scan::QUEUED,
            'progress' => 0,
        ]);
    }

    /**
     * @param  list<string>  $denyPaths
     * @return list<string>
     */
    private function normalizeDenyPaths(array $denyPaths): array
    {
        $clean = [];

        foreach ($denyPaths as $path) {
            $trimmed = trim($path);

            if ($trimmed === '') {
                continue;
            }

            if (! str_starts_with($trimmed, '/')) {
                $trimmed = '/'.$trimmed;
            }

            $clean[] = strtolower($trimmed);
        }

        return array_values(array_unique($clean));
    }
}
