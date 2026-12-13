<?php

namespace App\Jobs;

use App\Actions\StartArtexMission;
use App\Models\ArtexMission;
use App\Models\Scan;
use App\Models\User;
use App\Services\Artex\ArtexOrchestrator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Executes an ARTEX Planner-Worker DAST mission asynchronously in the database queue.
 *
 * Not retried ($tries = 1): workers send real HTTP requests to the verified target.
 * Permissions and target verification status are re-checked before execution.
 */
class RunArtexMission implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public int $missionId,
        public int $userId,
        public bool $resumeApproved = false,
        public ?string $lockOwner = null,
    ) {
    }

    public function handle(ArtexOrchestrator $orchestrator, StartArtexMission $gate): void
    {
        $mission = ArtexMission::query()->with(['target', 'scan'])->find($this->missionId);

        if ($mission === null) {
            return;
        }

        try {
            $user = User::query()->find($this->userId);

            if ($user === null || $mission->target === null || ! $gate->allows($user, $mission)) {
                $mission->update([
                    'status' => ArtexMission::FAILED,
                    'error_msg' => 'Misi dibatalkan: izin pengguna atau status verifikasi target telah berubah.',
                    'finished_at' => now(),
                ]);
                $mission->scan?->update(['status' => Scan::FAILED, 'finished_at' => now()]);

                return;
            }

            if ($mission->status === ArtexMission::CANCELLED) {
                $mission->update(['finished_at' => now()]);
                $mission->scan?->update(['status' => Scan::CANCELLED, 'finished_at' => now()]);

                return;
            }

            $orchestrator->run($mission, $user, $this->resumeApproved);
        } catch (Throwable $e) {
            report($e);

            if ($mission->fresh()?->status !== ArtexMission::CANCELLED) {
                $mission->update([
                    'status' => ArtexMission::FAILED,
                    'error_msg' => mb_substr($e->getMessage(), 0, 500),
                    'finished_at' => now(),
                ]);
                Scan::query()
                    ->whereKey($mission->scan_id)
                    ->where('status', '!=', Scan::CANCELLED)
                    ->update(['status' => Scan::FAILED, 'finished_at' => now()]);
            }
        } finally {
            $this->releaseLock($mission->target_id);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $mission = ArtexMission::query()->with('scan')->find($this->missionId);

        if ($mission !== null) {
            if ($mission->status !== ArtexMission::CANCELLED) {
                $mission->update([
                    'status' => ArtexMission::FAILED,
                    'error_msg' => $exception ? mb_substr($exception->getMessage(), 0, 500) : 'Worker berhenti tak terduga.',
                    'finished_at' => now(),
                ]);
                Scan::query()
                    ->whereKey($mission->scan_id)
                    ->where('status', '!=', Scan::CANCELLED)
                    ->update(['status' => Scan::FAILED, 'finished_at' => now()]);
            }

            $this->releaseLock($mission->target_id);
        }
    }

    private function releaseLock(int $targetId): void
    {
        if ($this->lockOwner !== null) {
            Cache::restoreLock(StartArtexMission::lockName($targetId), $this->lockOwner)->release();
        }
    }
}
