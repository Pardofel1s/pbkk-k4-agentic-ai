<?php

namespace App\Services\Artex;

use App\Models\ArtexIntent;
use App\Models\ArtexMission;
use App\Models\Finding;
use App\Models\ToolCall as ToolCallRecord;
use App\Models\User;
use App\Services\Agent\ToolExecutor;
use App\Services\Llm\ToolCall as LlmToolCall;
use App\Services\Scan\FindingRules;
use App\Tools\ToolContext;

/**
 * The ARTEX Worker Agent: claims a planned intent, enforces mission deny-path
 * guardrails, executes the authorized non-destructive DAST tool strictly through
 * Jejaksa's ToolExecutor + TargetScope, persists verified findings into `findings`
 * when synced with a backing Scan, and updates both graphs.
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
        $startedAtHr = hrtime(true);

        $intent->update([
            'status' => ArtexIntent::RUNNING,
            'worker_name' => $workerName,
            'started_at' => now(),
        ]);

        // Hard guardrail: refuse any URL matching the mission's deny-path rules before touching the network.
        $deniedPrefix = $mission->matchesDenyPath($intent->target_url);

        if ($deniedPrefix !== null) {
            $message = "Error: URL blocked by mission deny-path rule [{$deniedPrefix}].";
            $this->graph->recordExecution($mission, $intent, $message, [], null);

            $intent->update([
                'status' => ArtexIntent::SKIPPED,
                'duration_ms' => 0,
                'result_summary' => "Diblokir oleh aturan deny-path ({$deniedPrefix}).",
                'error_msg' => $message,
                'finished_at' => now(),
            ]);

            return $this->guard->wrapUntrustedEvidence($intent->tool_name, $message);
        }

        $context = new ToolContext($user, $mission->target, $mission->scan);
        $arguments = is_array($intent->arguments) ? $intent->arguments : ['url' => $intent->target_url];
        $beforeToolCallId = (int) (ToolCallRecord::query()->max('id') ?? 0);

        $output = $this->executor->execute(
            new LlmToolCall("artex-{$mission->id}-{$intent->id}", $intent->tool_name, $arguments),
            null,
            $context,
        );

        $durationMs = max(1, (int) round((hrtime(true) - $startedAtHr) / 1_000_000));

        $toolCall = ToolCallRecord::query()
            ->where('id', '>', $beforeToolCallId)
            ->where('loggable_id', $mission->target_id)
            ->latest('id')
            ->first();

        $isError = str_starts_with($output, 'Error:');
        $findings = $isError
            ? []
            : $this->findingRules->extract($intent->tool_name, $output, $intent->target_url);

        $this->persistFindingsToScan($mission, $findings);
        $this->graph->recordExecution($mission, $intent, $output, $findings, $toolCall);

        $summary = $isError
            ? mb_substr($output, 0, 280)
            : (count($findings) > 0
                ? count($findings).' temuan terdeteksi pada '.$intent->target_url
                : 'Tidak ada celah terdeteksi pada '.$intent->target_url);

        $intent->update([
            'tool_call_id' => $toolCall?->id,
            'status' => $isError ? ArtexIntent::FAILED : ArtexIntent::COMPLETED,
            'duration_ms' => $durationMs,
            'result_summary' => $summary,
            'error_msg' => $isError ? mb_substr($output, 0, 1000) : null,
            'finished_at' => now(),
        ]);

        return $this->guard->wrapUntrustedEvidence($intent->tool_name, $output);
    }

    /**
     * Persist verified FindingRules output directly to Jejaksa's `findings` table
     * (deduplicated per scan + vulnerability type + URL + parameter).
     *
     * @param  list<array{type: string, url: string, parameter: ?string, proof: string}>  $findings
     */
    private function persistFindingsToScan(ArtexMission $mission, array $findings): void
    {
        if (! $mission->sync_to_findings || $mission->scan === null || $findings === []) {
            return;
        }

        foreach ($findings as $finding) {
            $type = $this->findingRules->type($finding['type']);
            $url = mb_substr($finding['url'], 0, 500);
            $parameter = $finding['parameter'] === null ? null : mb_substr($finding['parameter'], 0, 150);

            $mission->scan->findings()->firstOrCreate(
                [
                    'vulnerability_type_id' => $type->id,
                    'url_terdampak' => $url,
                    'parameter' => $parameter,
                ],
                [
                    'severity' => $this->findingRules->severity($finding['type']),
                    'proof' => $finding['proof'],
                    'status' => Finding::OPEN,
                ],
            );
        }
    }
}
