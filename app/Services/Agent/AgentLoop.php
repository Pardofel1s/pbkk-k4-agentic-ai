<?php

namespace App\Services\Agent;

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\ToolCall as ToolCallRecord;
use App\Services\Llm\LlmClient;
use App\Services\Llm\LlmConfig;
use App\Services\Llm\ToolCall as LlmToolCall;
use App\Tools\ToolContext;
use App\Tools\ToolRegistry;

/**
 * The autonomous part of the agent: ask the LLM, optionally pause for Client
 * approval before running tools, run approved tools (respecting deny-path rules
 * and reusing results from a backing Scan), send results back, and answer in
 * plain Indonesian.
 *
 * A turn also has a time budget (config('llm.turn_timeout')): an LLM call only
 * starts when a whole LLM timeout still fits, and a tool only when
 * ToolExecutor::MAX_SECONDS still fits, so the turn ends before its deadline
 * and well inside the queued job's timeout.
 */
class AgentLoop
{
    private const HISTORY_LIMIT = 20;

    public function __construct(
        private readonly LlmClient $llm,
        private readonly ToolExecutor $executor,
        private readonly ToolRegistry $tools,
        private readonly PromptInjectionGuard $guard,
        private readonly SessionPlanner $planner,
    ) {
    }

    /**
     * Run one turn for the latest user message in the session.
     *
     * When $requireApproval is true and the LLM requests tool calls, no tool is
     * executed immediately: the proposed plan is stored in `$session->pending_plan`
     * and presented to the Client for approval first.
     */
    public function run(ChatSession $session, ToolContext $context, bool $requireApproval = false): ChatMessage
    {
        if (config('demo.enabled')) {
            $model = array_key_exists($session->model_llm, config('demo.models'))
                ? $session->model_llm
                : config('demo.default_model');

            $reply = $this->llm->chat($this->history($session), ['model' => $model, 'tools' => false]);

            return $this->say($session, $reply->content ?: 'Model tidak memberi jawaban.');
        }

        if ($this->cancelled($session, $context)) {
            return $this->finishCancelled($session, $context);
        }

        $latestUserPrompt = (string) ($session->chatMessages()
            ->where('role', 'user')
            ->latest('id')
            ->value('isi') ?? '');

        if (preg_match('/^\/plan(?:\s+(.*))?$/is', trim($latestUserPrompt), $matches) === 1) {
            return $this->runPlannerCommand($session, $context, trim((string) ($matches[1] ?? '')));
        }

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($context, $session)],
            ...$this->history($session),
        ];

        $maxSteps = max(1, (int) config('llm.max_steps', 5));
        $budget = (int) config('llm.turn_timeout', 420);
        $deadline = now()->getTimestamp() + $budget;
        $requestTimeout = $this->requestTimeout();

        for ($step = 0; $step < $maxSteps; $step++) {
            if ($this->cancelled($session, $context)) {
                return $this->finishCancelled($session, $context);
            }

            if ($this->secondsLeft($deadline) < $requestTimeout) {
                return $this->say($session, "Batas waktu {$budget} detik tercapai sebelum agent selesai. Coba persempit permintaannya.");
            }

            $reply = $this->llm->chat($messages);

            if ($this->cancelled($session, $context)) {
                return $this->finishCancelled($session, $context);
            }

            if (! $reply->hasToolCalls()) {
                return $this->say($session, $reply->content ?: 'Model tidak memberi jawaban.');
            }

            if ($requireApproval) {
                return $this->proposePlan($session, $context, $reply->content, $reply->toolCalls, $reply->raw['choices'][0]['message']);
            }

            $parent = $this->say($session, $reply->content ?? '');
            $messages[] = $reply->raw['choices'][0]['message'];

            foreach ($reply->toolCalls as $call) {
                if ($this->cancelled($session, $context)) {
                    return $this->finishCancelled($session, $context);
                }

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $call->id,
                    'content' => $this->runSingleCall($session, $call, $parent, $context, $deadline),
                ];
            }
        }

        return $this->say($session, "Batas {$maxSteps} langkah tercapai sebelum agent selesai. Coba persempit permintaannya.");
    }

    /**
     * Summarise the Client-approved plan in `$session->pending_plan` from the
     * results of `$context->scan`. The tools already ran once in RunScan (this job
     * is chained after it, see StartAgentTurn::approvePlan()), so no tool is called
     * here: a step without a scan result is reported to the LLM as not run.
     *
     * The assistant message is only created for the final answer, so a cancelled
     * or empty run leaves no blank chat row.
     */
    public function runApprovedPlan(ChatSession $session, ToolContext $context): ChatMessage
    {
        if ($this->cancelled($session, $context)) {
            return $this->finishCancelled($session, $context);
        }

        $plan = $session->pending_plan;

        if (! is_array($plan) || empty($plan['steps'])) {
            return $this->say($session, 'Tidak ada rencana pemeriksaan tertunda yang perlu dijalankan.');
        }

        $budget = (int) config('llm.turn_timeout', 420);
        $deadline = now()->getTimestamp() + $budget;

        $messages = [
            ['role' => 'system', 'content' => $this->systemPrompt($context, $session)],
            ...$this->history($session),
        ];

        if (is_array($plan['assistant_message'] ?? null)) {
            $messages[] = $plan['assistant_message'];
        }

        $scanToolCalls = $context->scan === null
            ? collect()
            : ToolCallRecord::query()
                ->with('tool')
                ->where('scan_id', $context->scan->id)
                ->oldest('id')
                ->get();

        $used = [];

        foreach ($plan['steps'] as $step) {
            if ($this->cancelled($session, $context)) {
                return $this->finishCancelled($session, $context);
            }

            $callId = (string) ($step['id'] ?? 'call');
            $toolName = (string) ($step['tool_name'] ?? '');
            $arguments = is_array($step['arguments'] ?? null) ? $step['arguments'] : [];
            $url = (string) ($arguments['url'] ?? $step['url'] ?? $context->target->base_url);

            $content = match (true) {
                ! (bool) ($step['approved'] ?? false) => 'Dilewati oleh pengguna saat tinjauan rencana.',
                ($denied = $session->matchesDenyPath($url)) !== null => "Error: URL blocked by session deny-path rule [{$denied}].",
                default => null,
            };

            if ($content === null) {
                // RunScan runs each plan step with its own arguments, so match tool + arguments; the tool alone is a fallback for older scans.
                $unused = $scanToolCalls->reject(fn (ToolCallRecord $record): bool => in_array($record->id, $used, true))
                    ->filter(fn (ToolCallRecord $record): bool => $record->tool?->nama === $toolName);
                $record = $unused->first(fn (ToolCallRecord $record): bool => ($record->parameter ?? []) == $arguments) ?? $unused->first();

                if ($record === null) {
                    $content = 'Error: langkah ini tidak dijalankan oleh scan, jadi tidak ada hasilnya.';
                } else {
                    $used[] = $record->id;
                    $content = $record->status === ToolExecutor::SUCCESS
                        ? $this->guard->wrapUntrustedEvidence($toolName, (string) ($record->hasil['output'] ?? 'Tool selesai tanpa output.'))
                        : 'Error: '.($record->error_msg ?: 'Tool gagal dijalankan.');
                }
            }

            $messages[] = ['role' => 'tool', 'tool_call_id' => $callId, 'content' => $content];
        }

        $session->update(['pending_plan' => null]);

        if ($this->cancelled($session, $context)) {
            return $this->finishCancelled($session, $context);
        }

        if ($this->secondsLeft($deadline) < $this->requestTimeout()) {
            return $this->sayWithEvidence($session, "Batas waktu {$budget} detik tercapai sebelum ringkasan selesai. Hasil tool sudah tersimpan pada tab Progres & Temuan.", $used);
        }

        $reply = $this->llm->chat($messages, ['tools' => false]);

        if ($this->cancelled($session, $context)) {
            return $this->finishCancelled($session, $context);
        }

        return $this->sayWithEvidence($session, $reply->content ?: 'Rencana pemeriksaan selesai dijalankan. Lihat detail pada tab Progres dan Temuan.', $used);
    }

    /**
     * Save the final answer and hang the scan's tool calls it is based on off it.
     *
     * @param  list<int>  $toolCallIds
     */
    private function sayWithEvidence(ChatSession $session, string $text, array $toolCallIds): ChatMessage
    {
        $message = $this->say($session, $text);
        ToolCallRecord::query()->whereKey($toolCallIds)->update(['chat_message_id' => $message->id]);

        return $message;
    }

    /**
     * Handle the `/plan` slash command using SessionPlanner (OWASP WSTG),
     * saving the structured plan into `pending_plan` for Client approval.
     */
    private function runPlannerCommand(ChatSession $session, ToolContext $context, string $objective): ChatMessage
    {
        $objective = $objective !== ''
            ? $objective
            : 'Audit permukaan keamanan web OWASP WSTG (header HTTP, cookie, CORS, konfigurasi) pada target ini.';

        $planned = $this->planner->plan($session, $context, $objective);

        if ($this->cancelled($session, $context)) {
            return $this->finishCancelled($session, $context);
        }

        if ($planned['steps'] === []) {
            return $this->say($session, 'Planner tidak menemukan langkah tool yang valid untuk objektif ini. Coba perjelas permintaannya.');
        }

        $session->update([
            'pending_plan' => [
                'status' => 'awaiting_approval',
                'mode' => 'planner',
                'reasoning' => $planned['reasoning'],
                'created_at' => now()->toIso8601String(),
                'assistant_message' => $planned['raw_assistant_message'],
                'steps' => $planned['steps'],
            ],
        ]);

        $lines = [];
        foreach ($planned['steps'] as $i => $step) {
            $num = str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT);
            $pillar = $step['pillar'] ?? 'Config';
            $denied = $step['denied_by_path'] ?? null;
            $suffix = $denied !== null ? " *(diblokir deny-path `{$denied}`)*" : '';
            $lines[] = "- **{$num} [{$pillar}]** `{$step['tool_name']}` → `{$step['url']}`{$suffix}";
        }

        $message = "**Planner OWASP WSTG (`/plan`):** {$planned['reasoning']}\n\n"
            .implode("\n", $lines)
            ."\n\nSetujui rencana di bawah untuk menjalankan pemindaian melalui mesin scan Jejaksa dan memperbarui Dual-Graph (ketik `/graf` untuk melihat graf).";

        return $this->say($session, $message);
    }

    /**
     * Save the proposed tool calls for Client approval without running any tool.
     *
     * @param  list<LlmToolCall>  $toolCalls
     * @param  array<string, mixed>  $rawAssistantMessage
     */
    private function proposePlan(
        ChatSession $session,
        ToolContext $context,
        ?string $assistantText,
        array $toolCalls,
        array $rawAssistantMessage,
    ): ChatMessage {
        $registeredNames = array_keys($this->tools->all());
        $steps = [];
        $lines = [];

        foreach ($toolCalls as $call) {
            $url = (string) ($call->arguments['url'] ?? $context->target->base_url);
            $deniedPrefix = $session->matchesDenyPath($url);
            $registered = in_array($call->name, $registeredNames, true);

            $steps[] = [
                'id' => $call->id,
                'tool_name' => $call->name,
                'arguments' => $call->arguments,
                'url' => $url,
                'registered' => $registered,
                'denied_by_path' => $deniedPrefix,
                'approved' => $registered && $deniedPrefix === null,
            ];

            $suffix = $deniedPrefix !== null
                ? " *(diblokir deny-path `{$deniedPrefix}`)*"
                : (! $registered ? ' *(tool tidak terdaftar)*' : '');
            $lines[] = "- `{$call->name}` → `{$url}`{$suffix}";
        }

        $session->update([
            'pending_plan' => [
                'status' => 'awaiting_approval',
                'created_at' => now()->toIso8601String(),
                'assistant_message' => $rawAssistantMessage,
                'steps' => $steps,
            ],
        ]);

        $intro = trim((string) $assistantText);
        $proposal = ($intro !== '' ? $intro."\n\n" : '')
            ."**Rencana pemeriksaan diusulkan (menunggu persetujuan):**\n"
            .implode("\n", $lines)
            ."\n\nSetujui rencana ini agar tool mulai dijalankan melalui mesin scan Jejaksa.";

        return $this->say($session, $proposal);
    }

    private function runSingleCall(
        ChatSession $session,
        LlmToolCall $call,
        ChatMessage $parent,
        ToolContext $context,
        int $deadline,
    ): string {
        if ($this->secondsLeft($deadline) < ToolExecutor::MAX_SECONDS) {
            return 'Error: no time left in this turn to run the tool.';
        }

        $url = (string) ($call->arguments['url'] ?? '');

        if ($url !== '' && ($denied = $session->matchesDenyPath($url)) !== null) {
            return "Error: URL blocked by session deny-path rule [{$denied}].";
        }

        $output = $this->executor->execute($call, $parent, $context);

        return str_starts_with($output, 'Error:')
            ? $output
            : $this->guard->wrapUntrustedEvidence($call->name, $output);
    }

    /**
     * Stop when the session's Batalkan was pressed (cache flag) or when the scan this
     * turn works for was cancelled from the scan list; the status is read fresh from
     * the database because the button runs in another request.
     */
    private function cancelled(ChatSession $session, ToolContext $context): bool
    {
        return StartAgentTurn::isCancelled($session)
            || ($context->scan !== null
                && Scan::query()->whereKey($context->scan->id)->value('status') === Scan::CANCELLED);
    }

    private function finishCancelled(ChatSession $session, ToolContext $context): ChatMessage
    {
        $session->update(['pending_plan' => null]);

        if ($context->scan !== null) {
            Scan::query()
                ->whereKey($context->scan->id)
                ->whereIn('status', [Scan::QUEUED, Scan::RUNNING])
                ->update([
                    'status' => Scan::CANCELLED,
                    'finished_at' => now(),
                ]);
        }

        StartAgentTurn::clearCancel($session);

        return $this->say($session, 'Permintaan dibatalkan oleh pengguna. Tidak ada tool atau pemindaian lanjutan yang dijalankan.');
    }

    private function requestTimeout(): int
    {
        $requestTimeout = (int) config('llm.timeout', 120);

        if (app(LlmConfig::class)->ollamaEnabled()) {
            $requestTimeout += (int) config('llm.ollama.timeout', 60);
        }

        return $requestTimeout;
    }

    private function secondsLeft(int $deadline): int
    {
        return $deadline - now()->getTimestamp();
    }

    private function say(ChatSession $session, string $text): ChatMessage
    {
        return $session->chatMessages()->create(['role' => 'assistant', 'isi' => $text]);
    }

    /**
     * The last user/assistant texts of the session, oldest first.
     *
     * @return list<array{role: string, content: string}>
     */
    private function history(ChatSession $session): array
    {
        return $session->chatMessages()
            ->whereIn('role', ['user', 'assistant'])
            ->where('isi', '!=', '')
            ->latest('id')
            ->limit(self::HISTORY_LIMIT)
            ->get()
            ->reverse()
            ->map(fn (ChatMessage $message): array => ['role' => $message->role, 'content' => $message->isi])
            ->values()
            ->all();
    }

    private function systemPrompt(ToolContext $context, ChatSession $session): string
    {
        $target = $context->target;
        $denyList = implode(', ', $session->activeDenyPaths());

        return implode("\n", [
            'You are a DAST (Dynamic Application Security Testing) assistant for a security vendor.',
            "You are testing the target \"{$target->nama}\" at {$target->base_url} ({$target->lingkungan}).",
            'Only test this target. Never send requests to other hosts; tools refuse URLs outside its scope.',
            $denyList !== '' ? "Avoid proposing paths matching deny-path guardrails: {$denyList}." : 'Follow all non-destructive guardrails.',
            'Use the available tools to gather evidence before drawing conclusions, and do not invent findings.',
            'Answer in Indonesian, briefly, and name the evidence each conclusion is based on.',
        ]);
    }
}
