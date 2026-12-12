<?php

use App\Actions\StartArtexMission;
use App\Models\ArtexGraphNode;
use App\Models\ArtexIntent;
use App\Models\ArtexMission;
use App\Models\Scan;
use App\Models\Target;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    public ?int $missionId = null;

    public int $targetId = 0;

    public string $objective = '';

    public int $maxCycles = 2;

    public int $tokenBudget = 20000;

    public string $denyPathsInput = '/logout, /delete, /transfer';

    public bool $requireApproval = false;

    public bool $syncToFindings = true;

    public string $modelLlm = '';

    public string $graphTab = 'asset';

    public string $workerTab = 'pipeline';

    public bool $showInspector = true;

    public ?int $selectedNodeId = null;

    public string $notice = '';

    public function mount(): void
    {
        $this->authorize('viewAny', ArtexMission::class);

        $this->targetId = (int) $this->scannableTargets()->value('id');
        $this->missionId = (int) ($this->visibleMissions()->value('id') ?: 0) ?: null;
        $this->modelLlm = (string) config('llm.model', 'qwen3:14b');
    }

    public function newMission(): void
    {
        $this->missionId = null;
        $this->selectedNodeId = null;
        $this->notice = '';
    }

    public function toggleInspector(): void
    {
        $this->showInspector = ! $this->showInspector;
    }

    public function applyPreset(string $preset): void
    {
        $this->objective = match ($preset) {
            'surface' => 'Petakan permukaan keamanan web target, periksa header HTTP, flag cookie sesi, kebijakan CORS, dan kebocoran informasi server.',
            'config' => 'Audit konfigurasi server target: periksa berkas sensitif terbuka, konfigurasi TLS/sertifikat, CORS, serta informasi debug.',
            'runtime' => 'Uji keamanan runtime aplikasi: periksa proteksi CSRF pada form, flag keamanan cookie, dan potensi reflected XSS pada parameter.',
            default => $this->objective,
        };
    }

    public function launchMission(StartArtexMission $start): void
    {
        $this->notice = '';
        $target = Target::query()->find($this->targetId);

        if ($target === null) {
            throw ValidationException::withMessages([
                'targetId' => 'Pilih target berstatus verified terlebih dahulu.',
            ]);
        }

        $denyPaths = array_values(array_filter(array_map(
            'trim',
            preg_split('/[\r\n,]+/', $this->denyPathsInput) ?: [],
        )));

        $mission = $start->handle(
            auth()->user(),
            $target,
            $this->objective,
            $this->maxCycles,
            $this->requireApproval,
            $this->modelLlm !== '' ? $this->modelLlm : null,
            $this->syncToFindings,
            $this->tokenBudget,
            $denyPaths,
        );

        $this->missionId = $mission->id;
        $this->selectedNodeId = null;
        $this->objective = '';
        $this->notice = "Misi ARTEX #{$mission->id} dijadwalkan untuk {$target->nama}.";
    }

    public function selectMission(int $id): void
    {
        $mission = ArtexMission::query()->findOrFail($id);
        $this->authorize('view', $mission);

        $this->missionId = $mission->id;
        $this->selectedNodeId = null;
        $this->notice = '';
    }

    public function approveMission(StartArtexMission $start): void
    {
        $mission = $this->currentMission();
        abort_if($mission === null, 404);

        $start->approve(auth()->user(), $mission);
        $this->notice = "Rencana siklus #{$mission->current_cycle} disetujui. Worker ARTEX sedang mengeksekusi intent.";
    }

    public function skipIntent(int $intentId): void
    {
        $mission = $this->currentMission();
        abort_if($mission === null, 404);
        $this->authorize('update', $mission);

        $intent = $mission->intents()
            ->whereKey($intentId)
            ->where('status', ArtexIntent::PENDING)
            ->firstOrFail();

        $intent->update([
            'status' => ArtexIntent::SKIPPED,
            'result_summary' => 'Dilewati oleh analyst saat tinjauan persetujuan.',
            'finished_at' => now(),
        ]);
    }

    public function cancelMission(): void
    {
        $mission = $this->currentMission();
        abort_if($mission === null, 404);
        $this->authorize('update', $mission);

        if ($mission->isActive()) {
            $mission->update([
                'status' => ArtexMission::CANCELLED,
                'finished_at' => now(),
            ]);

            $mission->scan?->update([
                'status' => Scan::CANCELLED,
                'finished_at' => now(),
            ]);

            $mission->intents()
                ->where('status', ArtexIntent::PENDING)
                ->update([
                    'status' => ArtexIntent::SKIPPED,
                    'result_summary' => 'Dibatalkan bersama misi.',
                    'finished_at' => now(),
                ]);

            $this->notice = "Misi ARTEX #{$mission->id} dibatalkan.";
        }
    }

    public function switchGraphTab(string $tab): void
    {
        if (in_array($tab, ['asset', 'exploration', 'all'], true)) {
            $this->graphTab = $tab;
            $this->workerTab = 'pipeline';
            $this->selectedNodeId = null;
            $this->showInspector = true;
        }
    }

    public function switchWorkerTab(string $tab): void
    {
        if (in_array($tab, ['pipeline', 'traffic'], true)) {
            $this->workerTab = $tab;
            $this->showInspector = true;
        }
    }

    public function selectNode(int $nodeId): void
    {
        $this->selectedNodeId = $this->selectedNodeId === $nodeId ? null : $nodeId;
    }

    public function with(): array
    {
        $mission = $this->currentMission();
        $nodes = $mission ? $mission->nodes : collect();
        $edges = $mission ? $mission->edges : collect();

        $filteredNodes = match ($this->graphTab) {
            'asset' => $nodes->where('graph_type', ArtexGraphNode::GRAPH_ASSET)->values(),
            'exploration' => $nodes->where('graph_type', ArtexGraphNode::GRAPH_EXPLORATION)->values(),
            default => $nodes->values(),
        };

        $selectedNode = $this->selectedNodeId
            ? $nodes->firstWhere('id', $this->selectedNodeId)
            : null;

        $availableModels = array_unique(array_merge(
            [(string) config('llm.model', 'qwen3:14b')],
            array_keys((array) config('demo.models', [])),
        ));

        $tokenPercent = $mission && $mission->token_budget > 0
            ? min(100, (int) round(($mission->tokens_used / $mission->token_budget) * 100))
            : 0;

        $intentsByCycle = $mission
            ? $mission->intents->groupBy('cycle')
            : collect();

        return [
            'missions' => $this->visibleMissions()->with('target')->withCount('intents')->take(20)->get(),
            'targets' => $this->scannableTargets()->get(),
            'mission' => $mission,
            'intentsByCycle' => $intentsByCycle,
            'filteredNodes' => $filteredNodes,
            'assetCount' => $nodes->where('graph_type', ArtexGraphNode::GRAPH_ASSET)->count(),
            'explorationCount' => $nodes->where('graph_type', ArtexGraphNode::GRAPH_EXPLORATION)->count(),
            'findingCount' => $nodes->where('kind', 'finding')->count(),
            'syncedFindingsCount' => $mission?->scan ? (int) $mission->scan->findings_count : 0,
            'tokenPercent' => $tokenPercent,
            'edges' => $edges,
            'selectedNode' => $selectedNode,
            'availableModels' => $availableModels,
            'polling' => $mission !== null && in_array($mission->status, [
                ArtexMission::QUEUED,
                ArtexMission::PLANNING,
                ArtexMission::RUNNING,
            ], true),
        ];
    }

    private function visibleMissions()
    {
        return ArtexMission::query()->visibleTo(auth()->user())->latest('id');
    }

    private function scannableTargets()
    {
        return Target::query()->where('status_verifikasi', Target::VERIFIED)->orderByDesc('id');
    }

    private function currentMission(): ?ArtexMission
    {
        if ($this->missionId === null) {
            return null;
        }

        $mission = ArtexMission::query()
            ->with([
                'target',
                'user',
                'scan' => fn ($query) => $query->withCount('findings'),
                'intents' => fn ($query) => $query->with('toolCall.tool')->orderBy('cycle')->orderByDesc('priority')->orderBy('id'),
                'nodes' => fn ($query) => $query->oldest('id'),
                'edges' => fn ($query) => $query->with(['source', 'target'])->oldest('id'),
            ])
            ->find($this->missionId);

        if ($mission === null || auth()->user()->cannot('view', $mission)) {
            return null;
        }

        return $mission;
    }
}; ?>

<div class="ai-shell {{ ($mission !== null && $showInspector) ? 'has-inspector' : '' }}">
    {{-- Left History Rail (ChatGPT / Claude style) --}}
    <aside class="ai-rail" aria-label="Riwayat misi ARTEX">
        <div class="flex items-center justify-between gap-2 border-b border-slate-800/80 px-3 py-3">
            <div class="flex items-center gap-2 min-w-0">
                <span class="flex h-6 w-6 items-center justify-center rounded-md bg-teal-950 text-teal-300 border border-teal-800/70">
                    <x-jejaksa.icon name="graph" size="14" />
                </span>
                <span class="truncate text-xs font-semibold text-slate-100">ARTEX</span>
            </div>
            @can('create', \App\Models\ArtexMission::class)
                <button
                    type="button"
                    wire:click="newMission"
                    class="inline-flex items-center gap-1 rounded-lg border border-slate-700/80 bg-slate-900/70 px-2.5 py-1 text-[11px] font-medium text-slate-200 hover:border-teal-500/70 hover:text-teal-200"
                >
                    <x-jejaksa.icon name="plus" size="13" />Baru
                </button>
            @endcan
        </div>

        <div class="flex-1 overflow-y-auto p-2 space-y-1">
            @forelse($missions as $item)
                @php
                    $dotColor = match ($item->status) {
                        \App\Models\ArtexMission::COMPLETED => 'bg-emerald-400',
                        \App\Models\ArtexMission::RUNNING, \App\Models\ArtexMission::PLANNING => 'bg-teal-400 animate-pulse',
                        \App\Models\ArtexMission::AWAITING_APPROVAL, \App\Models\ArtexMission::QUEUED => 'bg-amber-400',
                        \App\Models\ArtexMission::FAILED => 'bg-rose-400',
                        default => 'bg-slate-500',
                    };
                @endphp
                <button
                    type="button"
                    wire:key="artex-mission-{{ $item->id }}"
                    wire:click="selectMission({{ $item->id }})"
                    class="ai-rail-item {{ $missionId === $item->id ? 'is-active' : '' }}"
                >
                    <div class="flex items-center gap-2">
                        <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $dotColor }}"></span>
                        <span class="truncate text-xs font-medium text-slate-100">{{ Str::limit($item->objective, 44) }}</span>
                    </div>
                    <div class="mt-1 flex items-center justify-between pl-3.5 text-[10px] muted mono">
                        <span class="truncate">{{ $item->target?->nama ?? 'Target' }}</span>
                        <span class="shrink-0">#{{ $item->id }}</span>
                    </div>
                </button>
            @empty
                <div class="px-3 py-10 text-center text-xs muted">
                    Belum ada riwayat misi.
                </div>
            @endforelse
        </div>

        <div class="border-t border-slate-800/80 px-3 py-2.5 text-[10px] muted">
            Guardrail aktif · hanya target <span class="text-teal-300">verified</span>
        </div>
    </aside>

    {{-- Center Conversation Canvas --}}
    <section class="ai-main" @if($polling) wire:poll.2s @endif aria-label="Workspace ARTEX">
        @if($mission !== null)
            @php
                $missionTone = match ($mission->status) {
                    \App\Models\ArtexMission::COMPLETED => 'success',
                    \App\Models\ArtexMission::RUNNING, \App\Models\ArtexMission::PLANNING => 'info',
                    \App\Models\ArtexMission::AWAITING_APPROVAL, \App\Models\ArtexMission::QUEUED => 'warning',
                    \App\Models\ArtexMission::FAILED => 'danger',
                    default => 'neutral',
                };
            @endphp
            <header class="ai-topbar">
                <div class="flex min-w-0 items-center gap-2.5">
                    <h1 class="truncate text-sm font-semibold text-slate-100">Misi #{{ $mission->id }} · {{ $mission->target?->nama }}</h1>
                    <x-jejaksa.badge :value="$missionTone" :label="$mission->status" />
                    <span class="hidden rounded-full border border-slate-800 bg-slate-900/80 px-2.5 py-0.5 text-[11px] mono text-slate-300 md:inline-flex">
                        {{ number_format($mission->tokens_used) }} / {{ number_format($mission->token_budget) }} tok
                    </span>
                </div>

                <div class="flex shrink-0 items-center gap-2">
                    @if($mission->scan_id !== null)
                        <a href="{{ route('scans.show', ['record' => $mission->scan_id]) }}" wire:navigate class="rounded-lg border border-slate-700/80 bg-slate-900/70 px-2.5 py-1.5 text-[11px] font-medium text-teal-200 hover:border-teal-500">
                            Buka Scan #{{ $mission->scan_id }} ({{ $syncedFindingsCount }})
                        </a>
                    @endif
                    @if($mission->isActive() && auth()->user()->can('update', $mission))
                        <button type="button" wire:click="cancelMission" wire:loading.attr="disabled" class="rounded-lg border border-rose-500/50 bg-rose-950/40 px-2.5 py-1.5 text-[11px] font-medium text-rose-200 hover:bg-rose-950/70">
                            Batalkan
                        </button>
                    @endif
                    <button
                        type="button"
                        wire:click="toggleInspector"
                        class="rounded-lg border px-2.5 py-1.5 text-[11px] font-medium {{ $showInspector ? 'border-teal-600/80 bg-teal-950/50 text-teal-200' : 'border-slate-700/80 bg-slate-900/70 text-slate-300 hover:border-slate-500' }}"
                    >
                        Inspector
                    </button>
                </div>
            </header>

            {{-- Razor-thin progress bar --}}
            <div class="h-0.5 w-full bg-slate-900" role="progressbar" aria-valuenow="{{ $mission->progress }}" aria-valuemin="0" aria-valuemax="100">
                <div class="h-full bg-teal-400 transition-all duration-300" style="width: {{ $mission->progress }}%"></div>
            </div>

            <div class="ai-stream">
                <div class="ai-stream-inner space-y-6">
                    @if($notice !== '')
                        <div role="status" class="flex items-center justify-between gap-3 rounded-xl border border-teal-800/70 bg-teal-950/30 px-3.5 py-2 text-xs text-teal-200">
                            <span>{{ $notice }}</span>
                            <button type="button" wire:click="$set('notice', '')" aria-label="Tutup notifikasi">
                                <x-jejaksa.icon name="close" size="14" />
                            </button>
                        </div>
                    @endif

                    {{-- User Objective Turn --}}
                    <div class="flex flex-col items-end gap-1.5">
                        <div class="ai-user-msg whitespace-pre-wrap">{{ $mission->objective }}</div>
                        <div class="flex flex-wrap items-center justify-end gap-2 text-[11px] muted mono">
                            <span>{{ $mission->target?->base_url }}</span>
                            <span>·</span>
                            <span>{{ $mission->model_llm }}</span>
                            @if(! empty($mission->deny_paths))
                                <span>·</span>
                                <span class="text-rose-300/90">deny: {{ implode(', ', $mission->deny_paths) }}</span>
                            @endif
                        </div>
                    </div>

                    {{-- Claude Code-style Planner -> Worker Execution Steps --}}
                    @if($intentsByCycle->isNotEmpty())
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-avatar" aria-hidden="true">
                                <x-jejaksa.icon name="sparkles" size="15" />
                            </span>
                            <div class="min-w-0 flex-1 space-y-3">
                                @foreach($intentsByCycle as $cycleNum => $cycleIntents)
                                    <div wire:key="cycle-group-{{ $cycleNum }}" class="space-y-2">
                                        <div class="flex items-center gap-2 text-[11px] font-medium text-slate-400">
                                            <span class="mono uppercase tracking-wider text-teal-300/90">Siklus {{ $cycleNum }}/{{ $mission->max_cycles }}</span>
                                            <span class="text-slate-700">·</span>
                                            <span>{{ $cycleIntents->count() }} tool direncanakan</span>
                                        </div>

                                        @foreach($cycleIntents as $intent)
                                            @php
                                                $stepDot = match ($intent->status) {
                                                    \App\Models\ArtexIntent::COMPLETED => 'bg-emerald-400',
                                                    \App\Models\ArtexIntent::RUNNING, \App\Models\ArtexIntent::CLAIMED => 'bg-teal-400 animate-ping',
                                                    \App\Models\ArtexIntent::PENDING => 'bg-amber-400',
                                                    \App\Models\ArtexIntent::FAILED => 'bg-rose-400',
                                                    default => 'bg-slate-500',
                                                };
                                            @endphp
                                            <details wire:key="artex-intent-{{ $intent->id }}" class="ai-tool-step">
                                                <summary>
                                                    <div class="flex min-w-0 items-center gap-2.5">
                                                        <span class="h-2 w-2 shrink-0 rounded-full {{ $stepDot }}"></span>
                                                        <span class="mono font-semibold text-teal-200">{{ $intent->tool_name }}</span>
                                                        <span class="truncate text-slate-300">{{ $intent->title }}</span>
                                                    </div>
                                                    <div class="flex shrink-0 items-center gap-2 text-[11px] mono">
                                                        @if($intent->duration_ms !== null)
                                                            <span class="muted">{{ $intent->duration_ms }} ms</span>
                                                        @endif
                                                        <span class="rounded-full border border-slate-700/80 bg-slate-900 px-2 py-0.5 text-[10px] text-slate-300">{{ $intent->status }}</span>
                                                        @if($mission->status === \App\Models\ArtexMission::AWAITING_APPROVAL && $intent->status === \App\Models\ArtexIntent::PENDING && auth()->user()->can('update', $mission))
                                                            <button
                                                                type="button"
                                                                wire:click.stop="skipIntent({{ $intent->id }})"
                                                                class="rounded-md border border-slate-700 px-2 py-0.5 text-[10px] text-slate-300 hover:border-rose-400 hover:text-rose-200"
                                                            >
                                                                Lewati
                                                            </button>
                                                        @endif
                                                    </div>
                                                </summary>

                                                <div class="space-y-2 border-t border-slate-800/90 bg-[#070d18] px-3.5 py-3 text-xs">
                                                    <p class="mono text-[11px] text-slate-400">{{ $intent->pillar }} · {{ $intent->target_url }}@if($intent->worker_name) · {{ $intent->worker_name }}@endif</p>
                                                    @if($intent->rationale)
                                                        <p class="text-slate-300">{{ $intent->rationale }}</p>
                                                    @endif
                                                    @if($intent->result_summary)
                                                        <p class="text-teal-200">{{ $intent->result_summary }}</p>
                                                    @endif
                                                    @if($intent->toolCall?->hasil)
                                                        <pre class="max-h-56 overflow-auto rounded-lg border border-slate-800/80 bg-[#050a12] p-3 text-[11px] leading-relaxed text-slate-300">{{ Str::limit(($intent->toolCall->hasil['output'] ?? json_encode($intent->toolCall->hasil)), 1600) }}</pre>
                                                    @elseif($intent->error_msg)
                                                        <p class="text-rose-300">{{ $intent->error_msg }}</p>
                                                    @endif
                                                </div>
                                            </details>
                                        @endforeach
                                    </div>
                                @endforeach

                                {{-- Inline Claude Code Permission Prompt --}}
                                @if($mission->status === \App\Models\ArtexMission::AWAITING_APPROVAL && auth()->user()->can('update', $mission))
                                    <div class="rounded-xl border border-amber-500/40 bg-amber-950/20 p-4">
                                        <p class="text-xs font-semibold text-amber-200">Menunggu persetujuan sebelum Worker mengeksekusi tool</p>
                                        <p class="mt-1 text-xs text-slate-300">Tinjau intent di atas, klik <strong>Lewati</strong> jika ada yang tidak diperlukan, lalu lanjutkan.</p>
                                        <div class="mt-3 flex flex-wrap items-center gap-2">
                                            <button type="button" wire:click="approveMission" wire:loading.attr="disabled" class="btn-primary !min-h-[34px] !px-3.5 !py-1.5 text-xs">
                                                <x-jejaksa.icon name="check" size="14" />Setujui &amp; Jalankan Worker
                                            </button>
                                            <button type="button" wire:click="cancelMission" wire:loading.attr="disabled" class="btn-secondary !min-h-[34px] !px-3 !py-1.5 text-xs">
                                                Batalkan
                                            </button>
                                        </div>
                                    </div>
                                @endif
                            </div>
                        </div>
                    @endif

                    {{-- Live Thinking Indicator --}}
                    @if($polling)
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-avatar animate-pulse" aria-hidden="true">
                                <x-jejaksa.icon name="sparkles" size="15" />
                            </span>
                            <div class="pt-1 text-xs text-slate-300">
                                @if($mission->status === \App\Models\ArtexMission::PLANNING)
                                    Planner sedang menyusun intent siklus {{ $mission->current_cycle }}…
                                @elseif($mission->status === \App\Models\ArtexMission::RUNNING)
                                    Worker sedang mengeksekusi tool DAST ({{ $mission->progress }}%)…
                                @else
                                    Menunggu worker queue mengambil misi…
                                @endif
                            </div>
                        </div>
                    @endif

                    @if($mission->error_msg)
                        <div role="alert" class="rounded-xl border border-rose-500/50 bg-rose-950/35 px-4 py-3 text-xs text-rose-200">
                            {{ $mission->error_msg }}
                        </div>
                    @endif

                    {{-- Unboxed Editorial Assistant Synthesis (ChatGPT / Claude style) --}}
                    @if($mission->summary)
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-avatar" aria-hidden="true">
                                <x-jejaksa.icon name="sparkles" size="15" />
                            </span>
                            <div class="min-w-0 flex-1">
                                <div class="chat-md text-[14.5px] leading-relaxed text-slate-200">{!! Str::markdown($mission->summary, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                                <div class="mt-4 flex flex-wrap items-center gap-3 border-t border-slate-800/80 pt-3 text-[11px] muted mono">
                                    <span>{{ $assetCount }} aset</span>
                                    <span>·</span>
                                    <span>{{ $explorationCount }} cek</span>
                                    <span>·</span>
                                    <span class="{{ ($syncedFindingsCount > 0 || $findingCount > 0) ? 'text-amber-300' : 'text-emerald-300' }}">{{ $mission->scan_id ? $syncedFindingsCount : $findingCount }} temuan</span>
                                    @if($mission->scan_id)
                                        <span>·</span>
                                        <a href="{{ route('scans.show', ['record' => $mission->scan_id]) }}" wire:navigate class="text-link">Lihat di Scan #{{ $mission->scan_id }} →</a>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        @else
            {{-- Centered ChatGPT / Claude Welcome Canvas --}}
            <div class="ai-stream flex items-center justify-center">
                <div class="ai-stream-inner flex flex-col items-center text-center py-8">
                    <div class="mb-4 flex h-12 w-12 items-center justify-center rounded-2xl border border-teal-700/70 bg-teal-950/50 text-teal-300">
                        <x-jejaksa.icon name="graph" size="22" />
                    </div>
                    <h1 class="text-2xl font-semibold tracking-tight text-slate-100 md:text-3xl">Apa yang ingin diaudit hari ini?</h1>
                    <p class="mt-2 max-w-lg text-sm muted">
                        ARTEX memecah objektif DAST menjadi langkah Planner → Worker, membangun Asset &amp; Exploration Graph, lalu mencatat temuan terverifikasi ke Jejaksa.
                    </p>

                    @can('create', \App\Models\ArtexMission::class)
                        <div class="mt-6 flex flex-wrap justify-center gap-2">
                            <button type="button" wire:click="applyPreset('surface')" class="rounded-full border border-slate-700/90 bg-slate-900/70 px-3.5 py-2 text-xs text-slate-200 hover:border-teal-500/80 hover:text-teal-200">
                                Audit permukaan &amp; header HTTP
                            </button>
                            <button type="button" wire:click="applyPreset('config')" class="rounded-full border border-slate-700/90 bg-slate-900/70 px-3.5 py-2 text-xs text-slate-200 hover:border-teal-500/80 hover:text-teal-200">
                                Cek konfigurasi server &amp; TLS
                            </button>
                            <button type="button" wire:click="applyPreset('runtime')" class="rounded-full border border-slate-700/90 bg-slate-900/70 px-3.5 py-2 text-xs text-slate-200 hover:border-teal-500/80 hover:text-teal-200">
                                Uji runtime, cookie &amp; CSRF
                            </button>
                        </div>
                    @endcan
                </div>
            </div>
        @endif

        {{-- Floating Bottom Command Composer (Claude Code / ChatGPT style) --}}
        @can('create', \App\Models\ArtexMission::class)
            <div class="ai-composer-wrap" x-data="{ openOptions: false }">
                <form wire:submit="launchMission" class="ai-composer">
                    <label for="artex-objective" class="sr-only">Objektif DAST tingkat tinggi</label>
                    <textarea
                        id="artex-objective"
                        wire:model="objective"
                        wire:loading.attr="disabled"
                        wire:target="launchMission"
                        rows="2"
                        required
                        maxlength="1000"
                        class="ai-input"
                        placeholder="Tulis objektif DAST… mis. Audit header keamanan, cookie sesi, CORS, dan file sensitif pada target."
                        @keydown.ctrl.enter.prevent="$el.closest('form').requestSubmit()"
                        @keydown.meta.enter.prevent="$el.closest('form').requestSubmit()"
                    ></textarea>

                    @error('objective')<p class="px-1 pb-2 text-xs text-rose-300">{{ $message }}</p>@enderror
                    @error('targetId')<p class="px-1 pb-2 text-xs text-rose-300">{{ $message }}</p>@enderror

                    {{-- Collapsible Mission Options Drawer inside Composer --}}
                    <div x-cloak x-show="openOptions" class="mb-2.5 grid gap-3 rounded-xl border border-slate-800 bg-[#09111f] p-3 text-xs sm:grid-cols-3">
                        <div>
                            <label for="artex-cycles" class="mb-1 block text-[11px] muted">Maksimum siklus</label>
                            <select id="artex-cycles" wire:model="maxCycles" class="!py-1.5 text-xs">
                                <option value="1">1 siklus</option>
                                <option value="2">2 siklus</option>
                                <option value="3">3 siklus</option>
                            </select>
                        </div>
                        <div>
                            <label for="artex-token-budget" class="mb-1 block text-[11px] muted">Anggaran token</label>
                            <select id="artex-token-budget" wire:model="tokenBudget" class="!py-1.5 text-xs mono">
                                <option value="5000">5.000 token</option>
                                <option value="20000">20.000 token</option>
                                <option value="50000">50.000 token</option>
                            </select>
                        </div>
                        <div>
                            <label for="artex-deny-paths" class="mb-1 block text-[11px] muted">Deny paths</label>
                            <input id="artex-deny-paths" type="text" wire:model="denyPathsInput" class="!py-1.5 text-xs mono" placeholder="/logout, /delete, /transfer">
                        </div>
                        <div class="flex flex-wrap items-center gap-5 sm:col-span-3 pt-1">
                            <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-slate-300">
                                <input type="checkbox" wire:model="syncToFindings" class="h-3.5 w-3.5 rounded">
                                <span>Catat ke Scan &amp; Findings</span>
                            </label>
                            <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-slate-300">
                                <input type="checkbox" wire:model="requireApproval" class="h-3.5 w-3.5 rounded">
                                <span>Persetujuan manusia sebelum Worker jalan</span>
                            </label>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <label for="artex-target" class="sr-only">Target berizin</label>
                            <select id="artex-target" wire:model="targetId" class="ai-pill-select">
                                @foreach($targets as $target)
                                    <option value="{{ $target->id }}">{{ $target->nama }}</option>
                                @endforeach
                            </select>

                            <label for="artex-model" class="sr-only">Model LLM</label>
                            <select id="artex-model" wire:model="modelLlm" class="ai-pill-select mono">
                                @foreach($availableModels as $modelName)
                                    <option value="{{ $modelName }}">{{ $modelName }}</option>
                                @endforeach
                            </select>

                            <button
                                type="button"
                                @click="openOptions = !openOptions"
                                class="inline-flex items-center gap-1.5 rounded-full border border-slate-700/80 bg-[#0a1322] px-3 py-1 text-xs text-slate-300 hover:border-teal-500/70 hover:text-teal-200"
                                :aria-expanded="openOptions"
                            >
                                <x-jejaksa.icon name="settings" size="13" />
                                <span>Opsi</span>
                            </button>
                        </div>

                        <button
                            type="submit"
                            wire:loading.attr="disabled"
                            wire:target="launchMission"
                            class="ai-send-btn"
                            aria-label="Jalankan misi ARTEX"
                            title="Jalankan misi ARTEX (Ctrl+Enter)"
                        >
                            <span wire:loading.remove wire:target="launchMission">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" /></svg>
                            </span>
                            <span wire:loading wire:target="launchMission">
                                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle><path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4z"></path></svg>
                            </span>
                        </button>
                    </div>
                </form>
            </div>
        @endcan
    </section>

    {{-- Right Dual-Graph & Traffic Inspector Drawer --}}
    @if($mission !== null && $showInspector)
        <aside class="ai-drawer" aria-label="Inspector Dual-Graph dan Traffic Log">
            <div class="flex items-center gap-4 border-b border-slate-800/80 px-4 pt-2" role="tablist">
                <button type="button" role="tab" wire:click="switchGraphTab('asset')" aria-selected="{{ ($workerTab === 'pipeline' && $graphTab === 'asset') ? 'true' : 'false' }}" class="tab text-xs {{ ($workerTab === 'pipeline' && $graphTab === 'asset') ? 'active' : '' }}">
                    Asset ({{ $assetCount }})
                </button>
                <button type="button" role="tab" wire:click="switchGraphTab('exploration')" aria-selected="{{ ($workerTab === 'pipeline' && $graphTab === 'exploration') ? 'true' : 'false' }}" class="tab text-xs {{ ($workerTab === 'pipeline' && $graphTab === 'exploration') ? 'active' : '' }}">
                    Exploration ({{ $explorationCount }})
                </button>
                <button type="button" role="tab" wire:click="switchWorkerTab('traffic')" aria-selected="{{ $workerTab === 'traffic' ? 'true' : 'false' }}" class="tab text-xs {{ $workerTab === 'traffic' ? 'active' : '' }}">
                    Traffic
                </button>
            </div>

            <div class="flex-1 overflow-y-auto p-3.5 space-y-2.5">
                @if($workerTab === 'traffic')
                    @forelse($mission->intents as $intent)
                        <div wire:key="artex-traffic-{{ $intent->id }}" class="rounded-xl border border-slate-800 bg-slate-950/70 p-3 text-xs">
                            <div class="flex items-center justify-between gap-2 mono">
                                <span class="font-semibold text-teal-200">{{ $intent->tool_name }}</span>
                                <span class="text-[10px] muted">{{ $intent->duration_ms !== null ? $intent->duration_ms.' ms' : $intent->status }}</span>
                            </div>
                            <p class="mt-1 truncate mono text-[11px] text-slate-400">{{ $intent->target_url }}</p>
                            @if($intent->toolCall?->hasil)
                                <pre class="mt-2 max-h-36 overflow-auto rounded-lg bg-[#050a12] p-2 text-[11px] text-slate-300">{{ Str::limit(($intent->toolCall->hasil['output'] ?? json_encode($intent->toolCall->hasil)), 900) }}</pre>
                            @elseif($intent->error_msg)
                                <p class="mt-1.5 text-[11px] text-rose-300">{{ $intent->error_msg }}</p>
                            @endif
                        </div>
                    @empty
                        <p class="py-10 text-center text-xs muted">Belum ada jejak request.</p>
                    @endforelse
                @else
                    @forelse($filteredNodes as $node)
                        @php
                            $nodeTone = match ($node->status) {
                                'vulnerable' => $node->severity === 'high' || $node->severity === 'critical' ? 'danger' : 'warning',
                                'clean' => 'success',
                                'blocked' => 'neutral',
                                default => 'info',
                            };
                        @endphp
                        <button
                            type="button"
                            wire:key="graph-node-{{ $node->id }}"
                            wire:click="selectNode({{ $node->id }})"
                            class="flex w-full items-start justify-between gap-2.5 rounded-xl border p-2.5 text-left transition-colors {{ $selectedNodeId === $node->id ? 'border-teal-500/80 bg-teal-950/35' : 'border-slate-800/90 bg-slate-900/40 hover:border-slate-600' }}"
                        >
                            <div class="min-w-0">
                                <p class="mono text-[10px] uppercase tracking-wider text-teal-300/80">{{ $node->kind }}@if($node->severity) · {{ $node->severity }}@endif</p>
                                <p class="mt-0.5 truncate text-xs font-medium text-slate-100">{{ $node->label }}</p>
                            </div>
                            <x-jejaksa.badge :value="$nodeTone" :label="$node->status" />
                        </button>
                    @empty
                        <p class="py-10 text-center text-xs muted">Belum ada node pada graf ini.</p>
                    @endforelse

                    @if($selectedNode !== null)
                        <div class="rounded-xl border border-teal-700/70 bg-[#060c17] p-3 text-xs">
                            <p class="font-semibold text-teal-200">{{ $selectedNode->label }}</p>
                            <p class="mt-0.5 mono text-[10px] muted">{{ $selectedNode->node_key }}</p>
                            @if(! empty($selectedNode->metadata))
                                <pre class="mt-2 max-h-40 overflow-auto rounded-lg bg-[#040810] p-2.5 text-[11px] text-slate-300">{{ json_encode($selectedNode->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                            @endif
                            @php
                                $relatedEdges = $edges->filter(fn ($edge) => $edge->source_node_id === $selectedNode->id || $edge->target_node_id === $selectedNode->id);
                            @endphp
                            @if($relatedEdges->isNotEmpty())
                                <div class="mt-2 space-y-1 border-t border-slate-800 pt-2 text-[10px] muted mono">
                                    @foreach($relatedEdges as $edge)
                                        <p class="truncate">{{ $edge->source?->label }} <span class="text-teal-300">-[{{ $edge->relation }}]-></span> {{ $edge->target?->label }}</p>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                @endif
            </div>

            <div class="border-t border-slate-800/80 px-4 py-2.5 text-[11px] muted mono">
                <div class="flex items-center justify-between">
                    <span>Token</span>
                    <span class="{{ $mission->isTokenBudgetExceeded() ? 'text-rose-300' : 'text-teal-200' }}">{{ $tokenPercent }}%</span>
                </div>
                <div class="mt-1.5 h-1 w-full overflow-hidden rounded-full bg-slate-800">
                    <div class="h-full rounded-full {{ $mission->isTokenBudgetExceeded() ? 'bg-rose-400' : 'bg-teal-400' }}" style="width: {{ $tokenPercent }}%"></div>
                </div>
            </div>
        </aside>
    @endif
</div>
