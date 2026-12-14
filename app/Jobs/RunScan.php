<?php

namespace App\Jobs;

use App\Models\Finding;
use App\Models\Scan;
use App\Models\User;
use App\Services\Agent\ToolExecutor;
use App\Services\Llm\ToolCall;
use App\Services\Scan\FindingRules;
use App\Tools\ToolContext;
use App\Tools\ToolRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs the tools of a scan's profile against its target, one after another,
 * and turns their output into findings (FindingRules). Every tool call is
 * logged in `tool_calls` with the scan, so the scan page shows what ran.
 *
 * Not retried: tools send real requests to the target.
 */
class RunScan implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Up to 5 tools of ToolExecutor::MAX_SECONDS each. */
    public int $timeout = 660;

    /** Steps of an approved AI plan that fit in $timeout; later steps are not run (and are reported as such). */
    public const MAX_STEPS = 5;

    /**
     * @param  list<array{tool: string, arguments: array<string, mixed>}>  $steps  Steps of an approved AI plan, each run
     *                                                                            with its own arguments. Empty: every tool of the profile once on the base URL.
     */
    public function __construct(public int $scanId, public int $userId, public array $steps = [])
    {
    }

    public function handle(ToolExecutor $executor, ToolRegistry $tools, FindingRules $rules): void
    {
        $scan = Scan::query()->with(['target', 'scanProfile'])->find($this->scanId);

        if ($scan === null || $scan->status !== Scan::QUEUED) {
            return;
        }

        $user = User::query()->find($this->userId);

        // Ownership or permissions may have changed since the scan was queued.
        if ($user === null || $user->cannot('create', [Scan::class, $scan->target]) || ! $scan->scanProfile->isVisibleTo($user)) {
            $scan->update(['status' => Scan::FAILED, 'finished_at' => now()]);

            return;
        }

        $scan->update(['status' => Scan::RUNNING, 'started_at' => now()]);

        try {
            $context = new ToolContext($user, $scan->target, $scan);
            $steps = $this->runnableSteps($scan, array_keys($tools->all()));

            foreach ($steps as $i => ['tool' => $name, 'arguments' => $arguments]) {
                $url = (string) ($arguments['url'] ?? $scan->target->base_url);

                if ($scan->fresh()->status === Scan::CANCELLED) {
                    $scan->update(['finished_at' => now()]);

                    return;
                }

                $output = $executor->execute(new ToolCall("scan-{$scan->id}-{$i}", $name, $arguments), null, $context);

                foreach ($rules->extract($name, $output, $url) as $finding) {
                    $scan->findings()->create([
                        'vulnerability_type_id' => $rules->type($finding['type'])->id,
                        'severity' => $rules->severity($finding['type']),
                        'url_terdampak' => mb_substr($finding['url'], 0, 500),
                        'parameter' => $finding['parameter'] === null ? null : mb_substr($finding['parameter'], 0, 150),
                        'proof' => $finding['proof'],
                        'status' => Finding::OPEN,
                    ]);
                }

                $scan->update(['progress' => intdiv(($i + 1) * 100, max(1, count($steps)))]);
            }

            $scan->update(['status' => Scan::COMPLETED, 'progress' => 100, 'finished_at' => now()]);
            $this->closeFixedFindings($scan);
        } catch (Throwable $e) {
            report($e);
            $scan->update(['status' => Scan::FAILED, 'finished_at' => now()]);
        }
    }

    /**
     * What this scan runs. Plan steps are kept only when their tool is in the scan's profile
     * (the profile is what the visibility check above approved), and each tool validates
     * and scope-checks its own arguments.
     *
     * @param  list<string>  $registered
     * @return list<array{tool: string, arguments: array<string, mixed>}>
     */
    private function runnableSteps(Scan $scan, array $registered): array
    {
        $names = array_values(array_intersect($scan->scanProfile->pengaturan['tools'] ?? [], $registered));

        if ($this->steps === []) {
            return array_map(fn (string $name): array => ['tool' => $name, 'arguments' => ['url' => $scan->target->base_url]], $names);
        }

        $steps = array_values(array_filter($this->steps, fn (array $step): bool => in_array($step['tool'] ?? null, $names, true)));

        return array_slice($steps, 0, self::MAX_STEPS);
    }

    /**
     * A re-test closes each finding of the original scan that it no longer finds
     * (same vulnerability type and parameter).
     */
    private function closeFixedFindings(Scan $retest): void
    {
        if ($retest->retest_of_id === null) {
            return;
        }

        $stillThere = $retest->findings()->get()
            ->map(fn (Finding $f): string => $f->vulnerability_type_id.'|'.$f->parameter)
            ->all();

        Finding::query()
            ->where('scan_id', $retest->retest_of_id)
            ->whereIn('status', [Finding::OPEN, Finding::CONFIRMED])
            ->get()
            ->reject(fn (Finding $f): bool => in_array($f->vulnerability_type_id.'|'.$f->parameter, $stillThere, true))
            ->each(fn (Finding $f) => $f->update(['status' => Finding::FIXED]));
    }
}
