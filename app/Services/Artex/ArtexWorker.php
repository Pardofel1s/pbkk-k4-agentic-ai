<?php

namespace App\Services\Artex;

use App\Models\ArtexIntent;
use App\Models\ArtexMission;
use App\Models\ToolCall as ToolCallRecord;
use App\Models\User;
use App\Services\Agent\ToolExecutor;
use App\Services\Llm\ToolCall as LlmToolCall;
use App\Services\Scan\FindingRules;
use App\Tools\ToolContext;

/**
 * The ARTEX Worker Agent: claims a planned intent, executes the authorized
 * non-destructive DAST tool strictly through Jejaksa's ToolExecutor + TargetScope,
 * extracts deterministic findings, and updates both graphs.
 */
class ArtexWorker
{
    public function __construct(
        private readonly ToolExecutor $executor,
        private readonly FindingRules $findingRules,
        private readonly DualGraphBuilder $graph,
        private readonly PromptInjectionGuard $guard,
    ) {
    }

    /**
     * Execute one planned intent and return sanitized untrusted evidence for the next Planner cycle.
     */
    public function execute(ArtexMission $mission, ArtexIntent $intent, User $user, string $workerName = 'worker-1'): string
    {
        $intent->update([
            'status' => ArtexIntent::RUNNING,
            'worker_name' => $workerName,
            'started_at' => now(),
        ]);

        $context = new ToolContext($user, $mission->target, $mission->scan);
        $arguments = is_array($intent->arguments) ? $intent->arguments : ['url' => $intent->target_url];
        $beforeToolCallId = (int) (ToolCallRecord::query()->max('id') ?? 0);

        $output = $this->executor->execute(
            new LlmToolCall("artex-{$mission->id}-{$intent->id}", $intent->tool_name, $arguments),
            null,
            $context,
        );

        $toolCall = ToolCallRecord::query()
            ->where('id', '>', $beforeToolCallId)
            ->where('loggable_id', $mission->target_id)
            ->latest('id')
            ->first();

        $isError = str_starts_with($output, 'Error:');
        $findings = $isError
            ? []
            : $this->findingRules->extract($intent->tool_name, $output, $intent->target_url);

        $this->graph->recordExecution($mission, $intent, $output, $findings, $toolCall);

        $summary = $isError
            ? mb_substr($output, 0, 280)
            : (count($findings) > 0
                ? count($findings).' temuan terdeteksi pada '.$intent->target_url
                : 'Tidak ada celah terdeteksi pada '.$intent->target_url);

        $intent->update([
            'tool_call_id' => $toolCall?->id,
            'status' => $isError ? ArtexIntent::FAILED : ArtexIntent::COMPLETED,
            'result_summary' => $summary,
            'error_msg' => $isError ? mb_substr($output, 0, 1000) : null,
            'finished_at' => now(),
        ]);

        return $this->guard->wrapUntrustedEvidence($intent->tool_name, $output);
    }
}
