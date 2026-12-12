<?php

namespace App\Services\Artex;

use App\Models\ArtexGraphEdge;
use App\Models\ArtexGraphNode;
use App\Models\ArtexIntent;
use App\Models\ArtexMission;
use App\Models\ToolCall;
use App\Services\Scan\FindingRules;

/**
 * Maintains ARTEX's Dual-Graph state for each mission:
 *
 * 1. Asset Graph: target host, authorized scope rules, discovered endpoints,
 *    cookies, forms, ports, TLS posture, and disclosed server technologies.
 * 2. Exploration Graph: executed DAST intents, verified findings (CWE/OWASP),
 *    clean verifications, scope blocks, and indirect prompt-injection alerts.
 */
class DualGraphBuilder
{
    public function __construct(
        private readonly FindingRules $findingRules,
        private readonly PromptInjectionGuard $guard,
    ) {
    }

    /**
     * Seed the initial Asset Graph from the target and its authorized scope rules.
     */
    public function seedTargetSurface(ArtexMission $mission): ArtexGraphNode
    {
        $mission->loadMissing('target.targetScopeRules');
        $target = $mission->target;

        $rootNode = $this->upsertNode($mission, ArtexGraphNode::GRAPH_ASSET, 'target:root', [
            'kind' => 'target',
            'label' => "{$target->nama} ({$target->base_url})",
            'status' => 'discovered',
            'metadata' => [
                'base_url' => $target->base_url,
                'environment' => $target->lingkungan,
                'verified' => $target->isVerified(),
            ],
        ]);

        foreach ($target->targetScopeRules as $rule) {
            $scopeNode = $this->upsertNode(
                $mission,
                ArtexGraphNode::GRAPH_ASSET,
                "scope:{$rule->tipe}:{$rule->pola_domain}",
                [
                    'kind' => 'scope',
                    'label' => strtoupper($rule->tipe).": {$rule->pola_domain}",
                    'status' => $rule->tipe === 'exclude' ? 'blocked' : 'discovered',
                    'metadata' => [
                        'rule_type' => $rule->tipe,
                        'pattern' => $rule->pola_domain,
                    ],
                ],
            );

            $this->connect($mission, $rootNode, $scopeNode, $rule->tipe === 'exclude' ? 'blocked_by' : 'exposes');
        }

        return $rootNode;
    }

    /**
     * Record a worker's tool execution into both the Asset Graph and Exploration Graph.
     *
     * @param  list<array{type: string, url: string, parameter: ?string, proof: string}>  $findings
     */
    public function recordExecution(
        ArtexMission $mission,
        ArtexIntent $intent,
        string $rawOutput,
        array $findings,
        ?ToolCall $toolCall = null,
    ): void {
        $rootNode = $this->seedTargetSurface($mission);
        $checkedUrl = $this->extractCheckedUrl($rawOutput, $intent->target_url);

        $endpointNode = $this->upsertNode(
            $mission,
            ArtexGraphNode::GRAPH_ASSET,
            'endpoint:'.sha1(strtolower($checkedUrl)),
            [
                'kind' => 'endpoint',
                'label' => $checkedUrl,
                'status' => str_starts_with($rawOutput, 'Error:') ? 'blocked' : 'tested',
                'metadata' => [
                    'url' => $checkedUrl,
                    'last_tool' => $intent->tool_name,
                ],
            ],
        );
        $this->connect($mission, $rootNode, $endpointNode, 'exposes');

        $this->recordDiscoveredAssets($mission, $endpointNode, $intent->tool_name, $rawOutput);

        $isError = str_starts_with($rawOutput, 'Error:');
        $isScopeBlocked = $isError && str_contains(strtolower($rawOutput), 'outside the scope');

        $checkNode = $this->upsertNode(
            $mission,
            ArtexGraphNode::GRAPH_EXPLORATION,
            "intent:{$intent->id}",
            [
                'kind' => 'check',
                'label' => "[C{$intent->cycle}] {$intent->tool_name} — {$intent->title}",
                'status' => match (true) {
                    $isScopeBlocked => 'blocked',
                    $isError => 'blocked',
                    $findings !== [] => 'vulnerable',
                    default => 'clean',
                },
                'severity' => $findings !== [] ? $this->highestSeverity($findings) : null,
                'metadata' => [
                    'intent_id' => $intent->id,
                    'cycle' => $intent->cycle,
                    'pillar' => $intent->pillar,
                    'tool' => $intent->tool_name,
                    'target_url' => $checkedUrl,
                    'tool_call_id' => $toolCall?->id,
                    'findings_count' => count($findings),
                ],
            ],
        );

        $this->connect($mission, $endpointNode, $checkNode, 'tested_by');

        $injectionSignals = $this->guard->detectSignals($rawOutput);

        if ($injectionSignals !== []) {
            $guardNode = $this->upsertNode(
                $mission,
                ArtexGraphNode::GRAPH_EXPLORATION,
                "guard:injection:{$intent->id}",
                [
                    'kind' => 'guardrail',
                    'label' => 'Indirect prompt-injection signal neutralized',
                    'status' => 'blocked',
                    'severity' => 'info',
                    'metadata' => [
                        'signals' => $injectionSignals,
                        'tool' => $intent->tool_name,
                        'target_url' => $checkedUrl,
                    ],
                ],
            );

            $this->connect($mission, $checkNode, $guardNode, 'blocked_by');
        }

        if ($isError) {
            $blockNode = $this->upsertNode(
                $mission,
                ArtexGraphNode::GRAPH_EXPLORATION,
                "blocked:{$intent->id}",
                [
                    'kind' => 'blocked',
                    'label' => $isScopeBlocked ? 'Blocked by TargetScope guardrail' : 'Tool check refused/failed',
                    'status' => 'blocked',
                    'severity' => 'info',
                    'metadata' => [
                        'reason' => mb_substr($rawOutput, 0, 300),
                        'target_url' => $intent->target_url,
                    ],
                ],
            );

            $this->connect($mission, $checkNode, $blockNode, 'blocked_by');

            return;
        }

        if ($findings === []) {
            $cleanNode = $this->upsertNode(
                $mission,
                ArtexGraphNode::GRAPH_EXPLORATION,
                "clean:{$intent->tool_name}:".sha1(strtolower($checkedUrl)),
                [
                    'kind' => 'clean',
                    'label' => "Tidak ditemukan celah ({$intent->tool_name})",
                    'status' => 'clean',
                    'severity' => 'info',
                    'metadata' => [
                        'tool' => $intent->tool_name,
                        'url' => $checkedUrl,
                    ],
                ],
            );

            $this->connect($mission, $checkNode, $cleanNode, 'verified_clean');

            return;
        }

        foreach ($findings as $finding) {
            $slug = $finding['type'];
            $severity = $this->findingRules->severity($slug);
            $meta = FindingRules::TYPES[$slug] ?? null;
            $title = $meta[0] ?? $slug;
            $cwe = $meta[1] ?? null;
            $owasp = $meta[2] ?? null;
            $param = $finding['parameter'];

            $findingNode = $this->upsertNode(
                $mission,
                ArtexGraphNode::GRAPH_EXPLORATION,
                'finding:'.sha1("{$slug}|{$finding['url']}|{$param}"),
                [
                    'kind' => 'finding',
                    'label' => $param ? "{$title} ({$param})" : $title,
                    'status' => 'vulnerable',
                    'severity' => $severity,
                    'metadata' => [
                        'slug' => $slug,
                        'cwe' => $cwe,
                        'owasp' => $owasp,
                        'url' => $finding['url'],
                        'parameter' => $param,
                        'proof' => mb_substr($finding['proof'], 0, 600),
                    ],
                ],
            );

            $this->connect($mission, $checkNode, $findingNode, 'revealed');
        }
    }

    /**
     * Render a compact, injection-safe textual snapshot of both graphs for the Planner.
     */
    public function toPlannerContext(ArtexMission $mission): string
    {
        $nodes = $mission->nodes()->oldest('id')->get();
        $intents = $mission->intents()->oldest('id')->get();

        $assets = $nodes->where('graph_type', ArtexGraphNode::GRAPH_ASSET);
        $explorations = $nodes->where('graph_type', ArtexGraphNode::GRAPH_EXPLORATION);

        $lines = ['## Asset Graph (Discovered Surface)'];

        foreach ($assets as $node) {
            $lines[] = "- [{$node->kind}] {$node->label} (status: {$node->status})";
        }

        $lines[] = '';
        $lines[] = '## Exploration Graph (Completed Checks & Findings)';

        if ($explorations->isEmpty()) {
            $lines[] = '- Belum ada pengujian yang dijalankan.';
        } else {
            foreach ($explorations as $node) {
                $sev = $node->severity ? ", severity: {$node->severity}" : '';
                $lines[] = "- [{$node->kind}] {$node->label} (status: {$node->status}{$sev})";
            }
        }

        $lines[] = '';
        $lines[] = '## Already Executed (tool -> url)';

        if ($intents->isEmpty()) {
            $lines[] = '- None yet.';
        } else {
            foreach ($intents as $intent) {
                $lines[] = "- {$intent->tool_name} -> {$intent->target_url} [{$intent->status}]";
            }
        }

        return implode("\n", $lines);
    }

    private function recordDiscoveredAssets(
        ArtexMission $mission,
        ArtexGraphNode $endpointNode,
        string $toolName,
        string $output,
    ): void {
        if ($toolName === 'check_cookie_flags' && preg_match_all('/^  - ([^:\n]+):/m', $output, $matches)) {
            foreach (array_unique($matches[1]) as $cookieName) {
                $cookieNode = $this->upsertNode(
                    $mission,
                    ArtexGraphNode::GRAPH_ASSET,
                    'cookie:'.strtolower(trim($cookieName)),
                    [
                        'kind' => 'cookie',
                        'label' => 'Cookie: '.trim($cookieName),
                        'status' => 'discovered',
                        'metadata' => ['cookie' => trim($cookieName)],
                    ],
                );
                $this->connect($mission, $endpointNode, $cookieNode, 'exposes');
            }
        }

        if ($toolName === 'check_csrf_token' && preg_match_all('/^  - (form #\d+ action="[^"]*")$/m', $output, $matches)) {
            foreach (array_unique($matches[1]) as $formLabel) {
                $formNode = $this->upsertNode(
                    $mission,
                    ArtexGraphNode::GRAPH_ASSET,
                    'form:'.sha1($formLabel),
                    [
                        'kind' => 'form',
                        'label' => $formLabel,
                        'status' => 'discovered',
                        'metadata' => ['form' => $formLabel],
                    ],
                );
                $this->connect($mission, $endpointNode, $formNode, 'exposes');
            }
        }

        if ($toolName === 'scan_open_ports' && preg_match_all('/^(\d+\/(?:tcp|udp))\s+open\s+(\S+)/mi', $output, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $portNode = $this->upsertNode(
                    $mission,
                    ArtexGraphNode::GRAPH_ASSET,
                    'port:'.strtolower($match[1]),
                    [
                        'kind' => 'port',
                        'label' => "Port {$match[1]} ({$match[2]})",
                        'status' => 'discovered',
                        'metadata' => ['port' => $match[1], 'service' => $match[2]],
                    ],
                );
                $this->connect($mission, $endpointNode, $portNode, 'exposes');
            }
        }

        if ($toolName === 'check_info_disclosure' && preg_match_all('/^  - \[version-disclosure\] ([^:]+): (.+)$/m', $output, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $techNode = $this->upsertNode(
                    $mission,
                    ArtexGraphNode::GRAPH_ASSET,
                    'tech:'.strtolower(trim($match[1])),
                    [
                        'kind' => 'tech',
                        'label' => trim($match[1]).': '.mb_substr(trim($match[2]), 0, 80),
                        'status' => 'discovered',
                        'metadata' => ['header' => trim($match[1]), 'detail' => trim($match[2])],
                    ],
                );
                $this->connect($mission, $endpointNode, $techNode, 'exposes');
            }
        }

        if ($toolName === 'check_tls' && preg_match('/Protocol:\s*([^\n]+)/i', $output, $match)) {
            $tlsNode = $this->upsertNode(
                $mission,
                ArtexGraphNode::GRAPH_ASSET,
                'tls:protocol',
                [
                    'kind' => 'tls',
                    'label' => 'TLS '.trim($match[1]),
                    'status' => 'discovered',
                    'metadata' => ['protocol' => trim($match[1])],
                ],
            );
            $this->connect($mission, $endpointNode, $tlsNode, 'exposes');
        }
    }

    private function extractCheckedUrl(string $output, string $fallbackUrl): string
    {
        if (preg_match('#\bfor (\S+?)(?: \(HTTP \d+\))?:$#m', $output, $match) === 1) {
            return $match[1];
        }

        return $fallbackUrl;
    }

    /**
     * @param  list<array{type: string, url: string, parameter: ?string, proof: string}>  $findings
     */
    private function highestSeverity(array $findings): string
    {
        $rank = ['critical' => 4, 'high' => 3, 'medium' => 2, 'low' => 1, 'info' => 0];
        $best = 'info';

        foreach ($findings as $finding) {
            $severity = $this->findingRules->severity($finding['type']);

            if (($rank[$severity] ?? 0) > ($rank[$best] ?? 0)) {
                $best = $severity;
            }
        }

        return $best;
    }

    /**
     * @param  array{kind: string, label: string, status: string, severity?: ?string, metadata?: array<string, mixed>}  $attributes
     */
    private function upsertNode(ArtexMission $mission, string $graphType, string $nodeKey, array $attributes): ArtexGraphNode
    {
        return ArtexGraphNode::query()->updateOrCreate(
            [
                'artex_mission_id' => $mission->id,
                'graph_type' => $graphType,
                'node_key' => mb_substr($nodeKey, 0, 191),
            ],
            [
                'kind' => $attributes['kind'],
                'label' => mb_substr($attributes['label'], 0, 255),
                'status' => $attributes['status'],
                'severity' => $attributes['severity'] ?? null,
                'metadata' => $attributes['metadata'] ?? [],
            ],
        );
    }

    private function connect(
        ArtexMission $mission,
        ArtexGraphNode $source,
        ArtexGraphNode $target,
        string $relation,
    ): ArtexGraphEdge {
        return ArtexGraphEdge::query()->firstOrCreate([
            'artex_mission_id' => $mission->id,
            'source_node_id' => $source->id,
            'target_node_id' => $target->id,
            'relation' => $relation,
        ]);
    }
}
