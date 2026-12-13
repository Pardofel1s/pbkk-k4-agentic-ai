<?php

namespace App\Services\Artex;

use App\Models\ChatSession;
use App\Services\Llm\LlmClient;
use App\Tools\ToolContext;
use App\Tools\ToolRegistry;

/**
 * Structured OWASP WSTG DAST Planner invoked by `/plan` or `/artex` slash commands
 * inside `/agent`. Produces a prioritized JSON step plan validated strictly
 * against Jejaksa's ToolRegistry and session deny-paths without executing any tool.
 */
class SessionPlanner
{
    public function __construct(
        private readonly LlmClient $llm,
        private readonly ToolRegistry $tools,
        private readonly SessionDualGraph $graph,
    ) {
    }

    /**
     * Ask the LLM to decompose a DAST objective into structured non-destructive tool steps.
     *
     * @return array{reasoning: string, steps: list<array<string, mixed>>, raw_assistant_message: array<string, mixed>}
     */
    public function plan(ChatSession $session, ToolContext $context, string $objective): array
    {
        $target = $context->target;
        $registeredTools = array_keys($this->tools->all());
        $graphSummary = $this->graph->summarizeForPlanner($session);
        $denyList = implode(', ', $session->activeDenyPaths());

        $toolDescriptions = [];
        foreach ($this->tools->all() as $name => $tool) {
            $toolDescriptions[] = "- {$name}: {$tool->description()}";
        }

        $messages = [
            [
                'role' => 'system',
                'content' => implode("\n", [
                    'Anda adalah Planner DAST (OWASP WSTG v4.2) untuk platform Jejaksa.',
                    'Susun rencana pemeriksaan keamanan web non-destruktif dalam format JSON murni tanpa blok markdown.',
                    'Skema JSON wajib:',
                    '{"reasoning":"ringkasan singkat bahasa Indonesia","steps":[{"title":"judul langkah","pillar":"Recon|Config|Runtime","tool_name":"nama_tool_terdaftar","target_url":"URL dalam scope target","arguments":{"url":"URL"},"priority":90,"rationale":"alasan singkat"}]}',
                    'Aturan ketat:',
                    '1. Hanya gunakan tool dari daftar terdaftar. Maksimal 5 langkah terprioritas.',
                    '2. Semua URL wajib berada pada origin target '.$target->base_url.'.',
                    $denyList !== '' ? "3. Jangan mengusulkan path yang cocok dengan deny-path: {$denyList}." : '3. Patuhi guardrail non-destruktif.',
                    '4. Jangan menduplikasi tool yang sudah baru saja berhasil kecuali diminta.',
                    "Daftar tool terdaftar:\n".implode("\n", $toolDescriptions),
                ]),
            ],
            [
                'role' => 'user',
                'content' => implode("\n\n", [
                    "Target: {$target->nama} ({$target->base_url}, lingkungan: {$target->lingkungan})",
                    "Objektif pengguna: {$objective}",
                    "Ringkasan Dual-Graph sesi saat ini:\n{$graphSummary}",
                ]),
            ],
        ];

        $reply = $this->llm->chat($messages, ['tools' => false]);
        $decoded = $this->decodeJson((string) $reply->content);

        $reasoning = trim((string) ($decoded['reasoning'] ?? 'Rencana pemeriksaan OWASP WSTG disusun berdasarkan objektif Anda.'));
        $rawSteps = is_array($decoded['steps'] ?? null) ? $decoded['steps'] : [];

        $steps = [];
        $toolCallsPayload = [];
        $index = 0;

        foreach (array_slice($rawSteps, 0, 5) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $toolName = trim((string) ($item['tool_name'] ?? ''));

            if ($toolName === '' || ! in_array($toolName, $registeredTools, true)) {
                continue;
            }

            $index++;
            $callId = "plan_{$session->id}_{$index}";
            $url = trim((string) ($item['target_url'] ?? $item['arguments']['url'] ?? $target->base_url));
            $url = $url !== '' ? $url : $target->base_url;

            $arguments = is_array($item['arguments'] ?? null) ? $item['arguments'] : [];
            $arguments['url'] = (string) ($arguments['url'] ?? $url);

            $pillar = (string) ($item['pillar'] ?? 'Config');
            if (! in_array($pillar, ['Recon', 'Config', 'Runtime'], true)) {
                $pillar = 'Config';
            }

            $deniedPrefix = $session->matchesDenyPath($url);

            $steps[] = [
                'id' => $callId,
                'title' => mb_substr(trim((string) ($item['title'] ?? $toolName)), 0, 120),
                'pillar' => $pillar,
                'priority' => max(1, min(100, (int) ($item['priority'] ?? (100 - ($index * 10))))),
                'rationale' => mb_substr(trim((string) ($item['rationale'] ?? '')), 0, 240),
                'tool_name' => $toolName,
                'arguments' => $arguments,
                'url' => $url,
                'registered' => true,
                'denied_by_path' => $deniedPrefix,
                'approved' => $deniedPrefix === null,
            ];

            $toolCallsPayload[] = [
                'id' => $callId,
                'type' => 'function',
                'function' => [
                    'name' => $toolName,
                    'arguments' => json_encode($arguments, JSON_UNESCAPED_SLASHES) ?: '{}',
                ],
            ];
        }

        // Fallback baseline if the LLM returned unparseable JSON so `/plan` stays helpful & deterministic.
        if ($steps === [] && in_array('check_security_headers', $registeredTools, true)) {
            $fallbackTools = array_values(array_intersect(
                ['check_security_headers', 'check_cookie_flags', 'check_cors'],
                $registeredTools,
            ));

            foreach ($fallbackTools as $i => $toolName) {
                $callId = "plan_{$session->id}_".($i + 1);
                $arguments = ['url' => $target->base_url];
                $deniedPrefix = $session->matchesDenyPath($target->base_url);

                $steps[] = [
                    'id' => $callId,
                    'title' => 'Pemeriksaan '.$toolName,
                    'pillar' => $toolName === 'check_cookie_flags' ? 'Runtime' : 'Config',
                    'priority' => 90 - ($i * 10),
                    'rationale' => 'Langkah baseline OWASP WSTG untuk target ini.',
                    'tool_name' => $toolName,
                    'arguments' => $arguments,
                    'url' => $target->base_url,
                    'registered' => true,
                    'denied_by_path' => $deniedPrefix,
                    'approved' => $deniedPrefix === null,
                ];

                $toolCallsPayload[] = [
                    'id' => $callId,
                    'type' => 'function',
                    'function' => [
                        'name' => $toolName,
                        'arguments' => json_encode($arguments, JSON_UNESCAPED_SLASHES) ?: '{}',
                    ],
                ];
            }
        }

        return [
            'reasoning' => $reasoning,
            'steps' => $steps,
            'raw_assistant_message' => [
                'role' => 'assistant',
                'content' => $reasoning,
                'tool_calls' => $toolCallsPayload,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $raw): array
    {
        $trimmed = trim($raw);

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $matches)) {
            $trimmed = $matches[1];
        } elseif (($start = strpos($trimmed, '{')) !== false && ($end = strrpos($trimmed, '}')) !== false && $end > $start) {
            $trimmed = substr($trimmed, $start, $end - $start + 1);
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : [];
    }
}
