<?php

namespace App\Services\Artex;

use App\Models\ArtexIntent;
use App\Models\ArtexMission;
use App\Models\User;
use App\Services\Agent\ToolExecutor;

/**
 * Coordinates the autonomous Planner -> Worker -> Dual-Graph feedback loop for
 * an ARTEX mission inside Jejaksa's time budget, approval gate, and cancellation guardrails.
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

        if (! $resumeApproved) {
            $mission->update([
                'status' => ArtexMission::PLANNING,
                'started_at' => $mission->started_at ?? now(),
                'progress' => max(5, (int) $mission->progress),
                'error_msg' => null,
            ]);

            $this->graph->seedTargetSurface($mission);
        }

        $recentEvidence = '';
        $maxCycles = max(1, min(3, (int) $mission->max_cycles));
        $startCycle = $resumeApproved ? max(1, (int) $mission->current_cycle) : 1;

        for ($cycle = $startCycle; $cycle <= $maxCycles; $cycle++) {
            if ($this->isCancelled($mission)) {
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
                $mission->update([
                    'status' => ArtexMission::PLANNING,
                    'current_cycle' => $cycle,
                ]);

                $intents = $this->planner->planCycle($mission, $cycle, $recentEvidence);

                if ($intents->isEmpty()) {
                    break;
                }

                if ($mission->require_approval) {
                    $mission->update([
                        'status' => ArtexMission::AWAITING_APPROVAL,
                        'progress' => min(90, max(15, (int) $mission->progress)),
                    ]);

                    return $mission->fresh();
                }
            }

            if ($intents->isEmpty()) {
                continue;
            }

            $mission->update(['status' => ArtexMission::RUNNING]);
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
                $progress = (int) round(5 + (($cycle - 1) * $cycleShare) + ((($index + 1) / $totalInCycle) * $cycleShare));
                $mission->update(['progress' => min(92, $progress)]);
            }

            $recentEvidence = implode("\n\n", $cycleEvidence);
        }

        if ($this->isCancelled($mission)) {
            return $this->finishCancelled($mission);
        }

        $summary = $this->planner->synthesizeSummary($mission);

        $mission->update([
            'status' => ArtexMission::COMPLETED,
            'progress' => 100,
            'summary' => $summary,
            'finished_at' => now(),
        ]);

        return $mission->fresh();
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
        $mission->update(['finished_at' => now()]);

        return $mission->fresh();
    }

    private function secondsLeft(int $deadline): int
    {
        return $deadline - now()->getTimestamp();
    }
}
