<?php

namespace App\Services\Artex;

use App\Models\ChatSession;
use App\Models\Finding;
use App\Models\ToolCall as ToolCallRecord;
use App\Services\Agent\ToolExecutor;
use Illuminate\Support\Collection;

/**
 * Builds the ARTEX Dual-Graph (Asset Graph + Exploration Graph) directly from
 * a ChatSession's real target, scans, tool_calls, findings, and pending_plan
 * without requiring separate graph database tables.
 */
class SessionDualGraph
{
    /**
     * Build both graphs for UI rendering on `/agent`.
     *
     * @param  Collection<int, \App\Models\Scan>|null  $scans
     * @param  Collection<int, Finding>|null  $findings
     * @return array{
     *     asset_nodes: list<array<string, mixed>>,
     *     exploration_nodes: list<array<string, mixed>>,
     *     edges: list<array{from: string, to: string, relation: string}>,
     *     counts: array{asset: int, exploration: int, findings: int, edges: int}
     * }
     */
    public function build(ChatSession $session, ?Collection $scans = null, ?Collection $findings = null): array
    {
        $session->loadMissing('target');
        $target = $session->target;

        $assetNodes = [];
        $explorationNodes = [];
        $edges = [];

        $addAsset = function (string $key, string $kind, string $label, array $meta = []) use (&$assetNodes): void {
            if (! isset($assetNodes[$key])) {
                $assetNodes[$key] = [
                    'key' => $key,
                    'graph' => 'asset',
                    'kind' => $kind,
                    'label' => $label,
                    'status' => 'discovered',
                    'severity' => null,
                    'meta' => $meta,
                ];
            }
        };

        $addExploration = function (string $key, string $kind, string $label, string $status, ?string $severity = null, array $meta = []) use (&$explorationNodes): void {
            if (! isset($explorationNodes[$key])) {
                $explorationNodes[$key] = [
                    'key' => $key,
                    'graph' => 'exploration',
                    'kind' => $kind,
                    'label' => $label,
                    'status' => $status,
                    'severity' => $severity,
                    'meta' => $meta,
                ];
            }
        };

        $addEdge = function (string $from, string $to, string $relation) use (&$edges): void {
            $id = "{$from}|{$to}|{$relation}";
            if (! isset($edges[$id])) {
                $edges[$id] = ['from' => $from, 'to' => $to, 'relation' => $relation];
            }
        };

        $rootKey = 'asset:target:none';

        if ($target !== null) {
            $rootKey = 'asset:target:'.$target->id;
            $addAsset($rootKey, 'target', $target->base_url, [
                'nama' => $target->nama,
                'lingkungan' => $target->lingkungan,
                'verified' => $target->isVerified(),
            ]);
        }

        // Include any proposed plan steps waiting for Client approval.
        if ($session->hasPendingPlan()) {
            foreach ($session->pending_plan['steps'] ?? [] as $step) {
                $toolName = (string) ($step['tool_name'] ?? 'tool');
                $url = (string) ($step['url'] ?? $target?->base_url ?? '');
                $denied = $step['denied_by_path'] ?? null;
                $endpointKey = 'asset:url:'.md5($url);

                if ($url !== '') {
                    $addAsset($endpointKey, 'endpoint', $url);
                    $addEdge($rootKey, $endpointKey, 'exposes');
                }

                $stepKey = 'exp:plan:'.($step['id'] ?? md5($toolName.$url));
                $addExploration(
                    $stepKey,
                    $denied !== null ? 'blocked' : 'planned',
                    (string) ($step['title'] ?? $toolName),
                    $denied !== null ? 'blocked' : 'awaiting_approval',
                    null,
                    [
                        'tool' => $toolName,
                        'pillar' => $step['pillar'] ?? 'Config',
                        'priority' => $step['priority'] ?? null,
                        'rationale' => $step['rationale'] ?? null,
                        'url' => $url,
                    ],
                );
                $addEdge($url !== '' ? $endpointKey : $rootKey, $stepKey, $denied !== null ? 'blocked_by_deny_path' : 'planned_check');
            }
        }

        $scans ??= $session->scans()->with(['toolCalls.tool'])->latest('id')->get();
        $scanIds = $scans->pluck('id');
        $findings ??= $scanIds->isNotEmpty()
            ? Finding::query()->with('vulnerabilityType')->whereIn('scan_id', $scanIds)->latest('id')->get()
            : collect();

        $findingsByScan = $findings->groupBy('scan_id');

        foreach ($scans as $scan) {
            /** @var ToolCallRecord $toolCall */
            foreach ($scan->toolCalls as $toolCall) {
                $toolName = $toolCall->tool?->nama ?? 'tool';
                $url = (string) ($toolCall->parameter['url'] ?? $target?->base_url ?? '');
                $endpointKey = $url !== '' ? 'asset:url:'.md5($url) : $rootKey;

                if ($url !== '' && $url !== $target?->base_url) {
                    $addAsset($endpointKey, 'endpoint', $url);
                    $addEdge($rootKey, $endpointKey, 'exposes');
                }

                $output = (string) ($toolCall->hasil['output'] ?? '');
                $this->extractAssetsFromOutput($output, $endpointKey, $addAsset, $addEdge);

                $checkKey = 'exp:toolcall:'.$toolCall->id;
                $status = $toolCall->status === ToolExecutor::SUCCESS ? 'completed' : $toolCall->status;
                $addExploration($checkKey, 'check', "{$toolName} (Scan #{$scan->id})", $status, null, [
                    'tool' => $toolName,
                    'scan_id' => $scan->id,
                    'url' => $url,
                    'error' => $toolCall->error_msg,
                ]);
                $addEdge($endpointKey, $checkKey, 'tested_by');
            }

            foreach ($findingsByScan->get($scan->id, collect()) as $finding) {
                $url = (string) $finding->url_terdampak;
                $endpointKey = $url !== '' ? 'asset:url:'.md5($url) : $rootKey;

                if ($url !== '' && $url !== $target?->base_url) {
                    $addAsset($endpointKey, 'endpoint', $url);
                    $addEdge($rootKey, $endpointKey, 'exposes');
                }

                $findingKey = 'exp:finding:'.$finding->id;
                $label = $finding->vulnerabilityType?->nama ?? 'Temuan keamanan';
                $addExploration($findingKey, 'finding', $label, $finding->status, $finding->severity, [
                    'finding_id' => $finding->id,
                    'scan_id' => $finding->scan_id,
                    'url' => $url,
                    'parameter' => $finding->parameter,
                    'cwe' => $finding->vulnerabilityType?->kode_cwe,
                    'owasp' => $finding->vulnerabilityType?->kategori_owasp,
                ]);
                $addEdge($endpointKey, $findingKey, 'vulnerable_to');
            }
        }

        $assetList = array_values($assetNodes);
        $explorationList = array_values($explorationNodes);
        $edgeList = array_values($edges);

        return [
            'asset_nodes' => $assetList,
            'exploration_nodes' => $explorationList,
            'edges' => $edgeList,
            'counts' => [
                'asset' => count($assetList),
                'exploration' => count($explorationList),
                'findings' => $findings->count(),
                'edges' => count($edgeList),
            ],
        ];
    }

    /**
     * Compact text summary of the Dual-Graph fed to SessionPlanner on `/plan`.
     */
    public function summarizeForPlanner(ChatSession $session): string
    {
        $graph = $this->build($session);

        $assets = array_map(
            fn (array $n): string => "- [{$n['kind']}] {$n['label']}",
            array_slice($graph['asset_nodes'], 0, 12),
        );

        $explorations = array_map(
            fn (array $n): string => "- [{$n['kind']}:{$n['status']}] {$n['label']}",
            array_slice($graph['exploration_nodes'], 0, 12),
        );

        return "Asset Graph ({$graph['counts']['asset']}):\n"
            .($assets !== [] ? implode("\n", $assets) : '- belum ada aset')
            ."\n\nExploration Graph ({$graph['counts']['exploration']}):\n"
            .($explorations !== [] ? implode("\n", $explorations) : '- belum ada pemeriksaan');
    }

    /**
     * Extract lightweight asset nodes (cookies, headers, server banners) from raw tool output.
     *
     * @param  callable(string, string, string, array<string, mixed>=): void  $addAsset
     * @param  callable(string, string, string): void  $addEdge
     */
    private function extractAssetsFromOutput(string $output, string $endpointKey, callable $addAsset, callable $addEdge): void
    {
        if ($output === '') {
            return;
        }

        if (preg_match_all('/(?:cookie|Set-Cookie)\s*[:=]\s*([A-Za-z0-9_.-]+)/i', $output, $cookieMatches)) {
            foreach (array_slice(array_unique($cookieMatches[1]), 0, 5) as $cookieName) {
                $cookieKey = 'asset:cookie:'.strtolower($cookieName);
                $addAsset($cookieKey, 'cookie', "Cookie: {$cookieName}");
                $addEdge($endpointKey, $cookieKey, 'sets_cookie');
            }
        }

        if (preg_match('/Server:\s*([^\r\n]{2,60})/i', $output, $serverMatch)) {
            $banner = trim($serverMatch[1]);
            $serverKey = 'asset:server:'.md5($banner);
            $addAsset($serverKey, 'server', "Server: {$banner}");
            $addEdge($endpointKey, $serverKey, 'powered_by');
        }
    }
}
