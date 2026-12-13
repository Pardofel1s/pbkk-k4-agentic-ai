<?php

namespace App\Services\Artex;

use App\Models\ArtexIntent;
use App\Models\ArtexMission;
use App\Models\Scan;
use App\Models\User;
use App\Services\Agent\ToolExecutor;

/**
 * Coordinates the autonomous Planner -> Worker -> Dual-Graph feedback loop for
 * an ARTEX mission inside Jejaksa's time budget, token budget, approval gate,
 * Scan synchronization, and cancellation guardrails.
 */
class ArtexOrchestrator
{
    public function __construct(
        private readonly DualGraphBuilder $graph,
        private readonly ArtexPlanner $planner,
        private readonly ArtexWorker $worker,
    ) {
    }

    public function run(ArtexMission $mission, User $user, bool $resumeApproved = false): ArtexMission
    {
        $mission->loadMissing(['target.targetScopeRules', 'scan']);
        $budget = max(60, (int) config('llm.turn_timeout', 420));
        $deadline = now()->getTimestamp() + $budget;

        if ($this->isCancelled($mission)) {
            $this->skipRemainingIntents($mission);

            return $this->finishCancelled($mission);
        }

        if (! $resumeApproved) {
            $initialProgress = max(5, (int) $mission->progress);

            if (! $this->transitionUnlessCancelled($mission, [
                'status' => ArtexMission::PLANNING,
                'started_at' => $mission->started_at ?? now(),
                'progress' => $initialProgress,
                'error_msg' => null,
            ])) {
                $this->skipRemainingIntents($mission);

                return $this->finishCancelled($mission);
            }

            $this->syncScan($mission, Scan::RUNNING, $initialProgress, markStarted: true);
            $this->graph->seedTargetSurface($mission);
        }

        $recentEvidence = '';
        $maxCycles = max(1, min(3, (int) $mission->max_cycles));
        $startCycle = $resumeApproved ? max(1, (int) $mission->current_cycle) : 1;
        $stoppedByTokenBudget = false;

        for ($cycle = $startCycle; $cycle <= $maxCycles; $cycle++) {
            if ($this->isCancelled($mission)) {
                $this->skipRemainingIntents($mission);

                return $this->finishCancelled($mission);
            }

            if ($this->secondsLeft($deadline) < 30) {
                break;
            }

            if ($resumeApproved && $cycle === $startCycle) {
                $intents = $mission->intents()
                    ->where('cycle', $cycle)
                    ->where('status', ArtexIntent::PENDING)
                    ->orderByDesc('priority')
                    ->get();
                $resumeApproved = false;
            } else {
                if ($mission->fresh()->isTokenBudgetExceeded()) {
                    $stoppedByTokenBudget = true;

                    break;
                }

                if (! $this->transitionUnlessCancelled($mission, [
                    'status' => ArtexMission::PLANNING,
                    'current_cycle' => $cycle,
                ])) {
                    $this->skipRemainingIntents($mission);

                    return $this->finishCancelled($mission);
                }

                $intents = $this->planner->planCycle($mission, $cycle, $recentEvidence);

                if ($this->isCancelled($mission)) {
                    $this->skipRemainingIntents($mission);

                    return $this->finishCancelled($mission);
                }

                if ($intents->isEmpty()) {
                    break;
                }

                if ($mission->require_approval) {
                    $progress = min(90, max(15, (int) $mission->progress));

                    if (! $this->transitionUnlessCancelled($mission, [
                        'status' => ArtexMission::AWAITING_APPROVAL,
                        'progress' => $progress,
                    ])) {
                        $this->skipRemainingIntents($mission);

                        return $this->finishCancelled($mission);
                    }

                    $this->syncScan($mission, Scan::RUNNING, $progress);

                    return $mission->fresh();
                }
            }

            if ($intents->isEmpty()) {
                continue;
            }

            if (! $this->transitionUnlessCancelled($mission, ['status' => ArtexMission::RUNNING])) {
                $this->skipRemainingIntents($mission);

                return $this->finishCancelled($mission);
            }

            $cycleEvidence = [];
            $totalInCycle = $intents->count();

            foreach ($intents as $index => $intent) {
                if ($this->isCancelled($mission)) {
                    $this->skipRemainingIntents($mission);

                    return $this->finishCancelled($mission);
                }

                if ($this->secondsLeft($deadline) < ToolExecutor::MAX_SECONDS && $index > 0) {
                    $intent->update([
                        'status' => ArtexIntent::SKIPPED,
                        'result_summary' => 'Dilewati karena batas waktu misi hampir tercapai.',
                        'finished_at' => now(),
                    ]);

                    continue;
                }

                $workerName = 'worker-'.(($index % 2) + 1);
                $cycleEvidence[] = $this->worker->execute($mission, $intent, $user, $workerName);

                $cycleShare = 85 / $maxCycles;
                $progress = min(92, (int) round(5 + (($cycle - 1) * $cycleShare) + ((($index + 1) / $totalInCycle) * $cycleShare)));

                if (! $this->transitionUnlessCancelled($mission, ['progress' => $progress])) {
                    $this->skipRemainingIntents($mission);

                    return $this->finishCancelled($mission);
                }

                $this->syncScan($mission, Scan::RUNNING, $progress);
            }

            $recentEvidence = implode("\n\n", $cycleEvidence);
        }

        if ($this->isCancelled($mission)) {
            $this->skipRemainingIntents($mission);

            return $this->finishCancelled($mission);
        }

        $summary = $this->planner->synthesizeSummary($mission->fresh());

        if ($this->isCancelled($mission)) {
            $this->skipRemainingIntents($mission);

            return $this->finishCancelled($mission);
        }

        if ($stoppedByTokenBudget) {
            $summary .= "\n\n> **Catatan Anggaran Token:** Siklus perencanaan berikutnya dihentikan otomatis karena penggunaan token mencapai batas ({$mission->fresh()->tokens_used}/{$mission->token_budget} token).";
        }

        if (! $this->transitionUnlessCancelled($mission, [
            'status' => ArtexMission::COMPLETED,
            'progress' => 100,
            'summary' => $summary,
            'finished_at' => now(),
        ])) {
            $this->skipRemainingIntents($mission);

            return $this->finishCancelled($mission);
        }

        $this->syncScan($mission, Scan::COMPLETED, 100, markFinished: true);

        return $mission->fresh();
    }

    /**
     * Atomically update mission attributes only while it has not been cancelled.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function transitionUnlessCancelled(ArtexMission $mission, array $attributes): bool
    {
        $updated = ArtexMission::query()
            ->whereKey($mission->id)
            ->where('status', '!=', ArtexMission::CANCELLED)
            ->update($attributes);

        if ($updated === 0) {
            return false;
        }

        $mission->forceFill($attributes);

        return true;
    }

    private function syncScan(
        ArtexMission $mission,
        string $status,
        int $progress,
        bool $markStarted = false,
        bool $markFinished = false,
    ): void {
        if (! $mission->sync_to_findings || $mission->scan_id === null) {
            return;
        }

        $updates = [
            'status' => $status,
            'progress' => $progress,
        ];

        if ($markStarted && $mission->scan?->started_at === null) {
            $updates['started_at'] = now();
        }

        if ($markFinished) {
            $updates['finished_at'] = now();
        }

        $query = Scan::query()->whereKey($mission->scan_id);

        if ($status !== Scan::CANCELLED) {
            $query->where('status', '!=', Scan::CANCELLED);
        }

        $query->update($updates);
    }

    private function isCancelled(ArtexMission $mission): bool
    {
        return $mission->fresh()?->status === ArtexMission::CANCELLED;
    }

    private function skipRemainingIntents(ArtexMission $mission): void
    {
        $mission->intents()
            ->where('status', ArtexIntent::PENDING)
            ->update([
                'status' => ArtexIntent::SKIPPED,
                'result_summary' => 'Misi dibatalkan oleh pengguna.',
                'finished_at' => now(),
            ]);
    }

    private function finishCancelled(ArtexMission $mission): ArtexMission
    {
        ArtexMission::query()
            ->whereKey($mission->id)
            ->update([
                'status' => ArtexMission::CANCELLED,
                'finished_at' => $mission->fresh()?->finished_at ?? now(),
            ]);
        $this->syncScan($mission, Scan::CANCELLED, (int) $mission->progress, markFinished: true);

        return $mission->fresh();
    }

    private function secondsLeft(int $deadline): int
    {
        return $deadline - now()->getTimestamp();
    }
}
