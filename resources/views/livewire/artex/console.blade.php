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

    public ?int $selectedNodeId = null;

    public string $notice = '';

    public function mount(): void
    {
        $this->authorize('viewAny', ArtexMission::class);

        $this->targetId = (int) $this->scannableTargets()->value('id');
        $this->missionId = (int) ($this->visibleMissions()->value('id') ?: 0) ?: null;
        $this->modelLlm = (string) config('llm.model', 'qwen3:14b');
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
            $this->selectedNodeId = null;
        }
    }

    public function switchWorkerTab(string $tab): void
    {
        if (in_array($tab, ['pipeline', 'traffic'], true)) {
            $this->workerTab = $tab;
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

        return [
            'missions' => $this->visibleMissions()->with('target')->withCount('intents')->take(15)->get(),
            'targets' => $this->scannableTargets()->get(),
            'mission' => $mission,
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

<div>
    <div class="page-head !mb-5">
        <div>
            <p class="eyebrow mb-1">Planner · Worker · Dual-Graph</p>
            <h1 class="page-title">ARTEX Orchestrator</h1>
            <p class="page-description">Orkestrasi DAST multi-siklus berbasis arsitektur ARTEX dengan sinkronisasi Scan/Findings, anggaran token, dan guardrail deny-path.</p>
        </div>
    </div>

    <div class="mb-5 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-teal-700/70 bg-teal-950/30 px-4 py-2.5 text-xs text-teal-100">
        <span><strong>Guardrail aktif:</strong> hanya target <strong>verified</strong>, allowlist host, deny-path terproteksi, anggaran token, dan proteksi indirect prompt-injection.</span>
        <span class="mono text-[11px] text-teal-300/90">Engine: Laravel Queue + Dual-Graph + Findings Sync</span>
    </div>

    @if($notice !== '')
        <div role="status" class="info-box mb-5 flex items-center justify-between gap-4">
            <span>{{ $notice }}</span>
            <button type="button" wire:click="$set('notice', '')" aria-label="Tutup notifikasi">
                <x-jejaksa.icon name="close" size="16" />
            </button>
        </div>
    @endif

    <div class="grid items-start gap-5 xl:grid-cols-[270px_minmax(0,1fr)]">
        <aside class="panel flex flex-col gap-3 p-3.5" aria-label="Riwayat misi ARTEX">
            <div class="flex items-center justify-between px-1">
                <h2 class="text-xs font-semibold uppercase tracking-wider muted">Misi ARTEX</h2>
                <span class="text-[11px] muted mono">{{ $missions->count() }}</span>
            </div>

            <div class="flex max-h-[600px] flex-col gap-2 overflow-y-auto">
                @forelse($missions as $item)
                    @php
                        $tone = match ($item->status) {
                            \App\Models\ArtexMission::COMPLETED => 'success',
                            \App\Models\ArtexMission::RUNNING, \App\Models\ArtexMission::PLANNING => 'info',
                            \App\Models\ArtexMission::AWAITING_APPROVAL, \App\Models\ArtexMission::QUEUED => 'warning',
                            \App\Models\ArtexMission::FAILED => 'danger',
                            default => 'neutral',
                        };
                    @endphp
                    <button
                        type="button"
                        wire:key="artex-mission-{{ $item->id }}"
                        wire:click="selectMission({{ $item->id }})"
                        class="block w-full rounded-lg border p-3 text-left transition-colors {{ $missionId === $item->id ? 'border-teal-600 bg-teal-950/50 text-slate-100' : 'border-slate-800 bg-slate-900/40 text-slate-300 hover:border-slate-600' }}"
                    >
                        <div class="flex items-center justify-between gap-2">
                            <span class="text-xs font-semibold mono">#{{ $item->id }} · {{ $item->target?->nama ?? 'Target' }}</span>
                            <x-jejaksa.badge :value="$tone" :label="$item->status" />
                        </div>
                        <p class="mt-1.5 line-clamp-2 text-xs text-slate-300">{{ $item->objective }}</p>
                        <div class="mt-2 flex items-center justify-between text-[10px] muted mono">
                            <span>Siklus {{ $item->current_cycle }}/{{ $item->max_cycles }}</span>
                            <span>{{ $item->intents_count }} intent</span>
                        </div>
                    </button>
                @empty
                    <div class="rounded-lg border border-dashed border-slate-800 px-3 py-8 text-center text-xs muted">
                        Belum ada misi ARTEX.
                    </div>
                @endforelse
            </div>
        </aside>

        <div class="flex min-w-0 flex-col gap-5">
            @can('create', \App\Models\ArtexMission::class)
                <section class="panel p-5" aria-label="Luncurkan misi ARTEX">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-semibold text-slate-100">Luncurkan Misi Baru</h2>
                            <p class="text-xs muted">Planner memecah objektif menjadi intent terukur lalu Worker mengeksekusinya via ToolExecutor.</p>
                        </div>
                        <div class="flex flex-wrap gap-1.5">
                            <button type="button" wire:click="applyPreset('surface')" class="rounded-md border border-slate-700 px-2.5 py-1 text-[11px] text-slate-300 hover:border-teal-500 hover:text-teal-200">Audit Permukaan</button>
                            <button type="button" wire:click="applyPreset('config')" class="rounded-md border border-slate-700 px-2.5 py-1 text-[11px] text-slate-300 hover:border-teal-500 hover:text-teal-200">Konfigurasi & TLS</button>
                            <button type="button" wire:click="applyPreset('runtime')" class="rounded-md border border-slate-700 px-2.5 py-1 text-[11px] text-slate-300 hover:border-teal-500 hover:text-teal-200">Runtime & Sesi</button>
                        </div>
                    </div>

                    <form wire:submit="launchMission" class="space-y-4">
                        <div class="grid gap-4 md:grid-cols-2 lg:grid-cols-4">
                            <div>
                                <label for="artex-target" class="mb-1 block text-xs muted">Target berizin</label>
                                <select id="artex-target" wire:model="targetId" class="text-sm">
                                    @foreach($targets as $target)
                                        <option value="{{ $target->id }}">{{ $target->nama }} — {{ $target->base_url }}</option>
                                    @endforeach
                                </select>
                                @error('targetId')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="artex-cycles" class="mb-1 block text-xs muted">Maksimum siklus</label>
                                <select id="artex-cycles" wire:model="maxCycles" class="text-sm">
                                    <option value="1">1 siklus (cepat)</option>
                                    <option value="2">2 siklus (adaptif)</option>
                                    <option value="3">3 siklus (mendalam)</option>
                                </select>
                            </div>
                            <div>
                                <label for="artex-token-budget" class="mb-1 block text-xs muted">Anggaran token</label>
                                <select id="artex-token-budget" wire:model="tokenBudget" class="text-sm mono">
                                    <option value="5000">5.000 token</option>
                                    <option value="20000">20.000 token</option>
                                    <option value="50000">50.000 token</option>
                                </select>
                            </div>
                            <div>
                                <label for="artex-model" class="mb-1 block text-xs muted">Model LLM</label>
                                <select id="artex-model" wire:model="modelLlm" class="text-sm mono">
                                    @foreach($availableModels as $modelName)
                                        <option value="{{ $modelName }}">{{ $modelName }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>

                        <div class="grid gap-4 lg:grid-cols-3">
                            <div class="lg:col-span-2">
                                <label for="artex-objective" class="mb-1 block text-xs muted">Objektif DAST tingkat tinggi</label>
                                <textarea
                                    id="artex-objective"
                                    wire:model="objective"
                                    rows="2"
                                    required
                                    maxlength="1000"
                                    placeholder="mis. Petakan permukaan aplikasi web target dan identifikasi miskonfigurasi header, cookie, CORS, serta file sensitif."
                                ></textarea>
                                @error('objective')<p class="error">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <label for="artex-deny-paths" class="mb-1 block text-xs muted">Deny paths (dipisah koma)</label>
                                <textarea
                                    id="artex-deny-paths"
                                    wire:model="denyPathsInput"
                                    rows="2"
                                    class="mono text-xs"
                                    placeholder="/logout, /delete, /transfer"
                                ></textarea>
                                <p class="mt-1 text-[10px] muted">Path ini selalu diblokir Worker sebelum request keluar.</p>
                            </div>
                        </div>

                        <div class="flex flex-wrap items-center justify-between gap-4">
                            <div class="flex flex-wrap items-center gap-5">
                                <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-slate-300">
                                    <input type="checkbox" wire:model="syncToFindings" class="h-4 w-4 rounded">
                                    <span>Catat temuan otomatis ke Scan &amp; Findings</span>
                                </label>
                                <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-slate-300">
                                    <input type="checkbox" wire:model="requireApproval" class="h-4 w-4 rounded">
                                    <span>Persetujuan manusia sebelum Worker jalan</span>
                                </label>
                            </div>

                            <button
                                type="submit"
                                wire:loading.attr="disabled"
                                wire:target="launchMission"
                                class="btn-primary text-xs"
                            >
                                <span wire:loading.remove wire:target="launchMission" class="inline-flex items-center gap-1.5">
                                    <x-jejaksa.icon name="play" size="15" />Jalankan Misi ARTEX
                                </span>
                                <span wire:loading.inline-flex wire:target="launchMission" class="items-center gap-1.5">
                                    Menjadwalkan…
                                </span>
                            </button>
                        </div>
                    </form>
                </section>
            @endcan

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
                <div @if($polling) wire:poll.2s @endif class="flex flex-col gap-5">
                    <section class="panel p-5" aria-label="Status misi aktif">
                        <div class="flex flex-wrap items-start justify-between gap-4">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2.5">
                                    <h2 class="text-base font-semibold text-slate-100">Misi #{{ $mission->id }} — {{ $mission->target?->nama }}</h2>
                                    <x-jejaksa.badge :value="$missionTone" :label="$mission->status" />
                                </div>
                                <p class="mt-1.5 text-sm text-slate-300">{{ $mission->objective }}</p>
                                <p class="mt-1 text-[11px] muted mono">
                                    Target: {{ $mission->target?->base_url }} · Model: {{ $mission->model_llm }} · Siklus {{ $mission->current_cycle }}/{{ $mission->max_cycles }}
                                </p>
                                @if(! empty($mission->deny_paths))
                                    <div class="mt-2 flex flex-wrap items-center gap-1.5">
                                        <span class="text-[10px] uppercase tracking-wider muted">Deny:</span>
                                        @foreach($mission->deny_paths as $path)
                                            <span class="rounded border border-rose-500/40 bg-rose-950/30 px-2 py-0.5 text-[10px] mono text-rose-200">{{ $path }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>

                            <div class="flex flex-wrap items-center gap-2">
                                @if($mission->scan_id !== null)
                                    <a href="{{ route('scans.show', ['record' => $mission->scan_id]) }}" wire:navigate class="btn-secondary !min-h-[36px] text-xs">
                                        Buka Scan #{{ $mission->scan_id }} &amp; Temuan
                                    </a>
                                @endif
                                @if($mission->status === \App\Models\ArtexMission::AWAITING_APPROVAL && auth()->user()->can('update', $mission))
                                    <button
                                        type="button"
                                        wire:click="approveMission"
                                        wire:loading.attr="disabled"
                                        class="btn-primary !min-h-[36px] text-xs"
                                    >
                                        <x-jejaksa.icon name="check" size="15" />Setujui &amp; Jalankan Worker
                                    </button>
                                @endif
                                @if($mission->isActive() && auth()->user()->can('update', $mission))
                                    <button
                                        type="button"
                                        wire:click="cancelMission"
                                        wire:loading.attr="disabled"
                                        class="btn-danger !min-h-[36px] text-xs"
                                    >
                                        Batalkan
                                    </button>
                                @endif
                            </div>
                        </div>

                        <div class="mt-4">
                            <div class="mb-1.5 flex items-center justify-between text-xs">
                                <span class="muted">Progres Orkestrasi</span>
                                <span class="mono font-semibold text-teal-300">{{ $mission->progress }}%</span>
                            </div>
                            <div class="h-2.5 w-full overflow-hidden rounded-full bg-slate-800" role="progressbar" aria-valuenow="{{ $mission->progress }}" aria-valuemin="0" aria-valuemax="100">
                                <div class="h-full rounded-full bg-teal-400 transition-all duration-300" style="width: {{ $mission->progress }}%"></div>
                            </div>
                        </div>

                        <div class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                            <div class="rounded-lg border border-slate-800 bg-slate-950/60 p-3">
                                <p class="text-[11px] uppercase tracking-wider muted">Asset Graph</p>
                                <p class="mt-1 text-lg font-semibold text-slate-100 mono">{{ $assetCount }} node</p>
                            </div>
                            <div class="rounded-lg border border-slate-800 bg-slate-950/60 p-3">
                                <p class="text-[11px] uppercase tracking-wider muted">Exploration Graph</p>
                                <p class="mt-1 text-lg font-semibold text-slate-100 mono">{{ $explorationCount }} node</p>
                            </div>
                            <div class="rounded-lg border border-slate-800 bg-slate-950/60 p-3">
                                <p class="text-[11px] uppercase tracking-wider muted">Findings Tersinkron</p>
                                <p class="mt-1 text-lg font-semibold {{ ($syncedFindingsCount > 0 || $findingCount > 0) ? 'text-amber-300' : 'text-emerald-300' }} mono">
                                    {{ $mission->scan_id ? $syncedFindingsCount : $findingCount }} celah
                                </p>
                            </div>
                            <div class="rounded-lg border border-slate-800 bg-slate-950/60 p-3">
                                <div class="flex items-center justify-between text-[11px] uppercase tracking-wider muted">
                                    <span>Anggaran Token</span>
                                    <span class="mono">{{ $tokenPercent }}%</span>
                                </div>
                                <p class="mt-1 text-sm font-semibold {{ $mission->isTokenBudgetExceeded() ? 'text-rose-300' : 'text-teal-200' }} mono">
                                    {{ number_format($mission->tokens_used) }} / {{ number_format($mission->token_budget) }}
                                </p>
                                <div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-slate-800">
                                    <div class="h-full rounded-full {{ $mission->isTokenBudgetExceeded() ? 'bg-rose-400' : 'bg-teal-400' }}" style="width: {{ $tokenPercent }}%"></div>
                                </div>
                            </div>
                        </div>

                        @if($mission->error_msg)
                            <div role="alert" class="mt-4 rounded-lg border border-rose-500/50 bg-rose-950/40 p-3 text-xs text-rose-200">
                                {{ $mission->error_msg }}
                            </div>
                        @endif
                    </section>

                    <div class="grid gap-5 lg:grid-cols-2">
                        <section class="panel flex flex-col overflow-hidden" aria-label="Dual-Graph ARTEX">
                            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-700/80 bg-slate-950/60 px-4 pt-2">
                                <div class="flex items-center gap-5" role="tablist">
                                    <button type="button" role="tab" wire:click="switchGraphTab('asset')" aria-selected="{{ $graphTab === 'asset' ? 'true' : 'false' }}" class="tab {{ $graphTab === 'asset' ? 'active' : '' }}">
                                        Asset Graph ({{ $assetCount }})
                                    </button>
                                    <button type="button" role="tab" wire:click="switchGraphTab('exploration')" aria-selected="{{ $graphTab === 'exploration' ? 'true' : 'false' }}" class="tab {{ $graphTab === 'exploration' ? 'active' : '' }}">
                                        Exploration Graph ({{ $explorationCount }})
                                    </button>
                                    <button type="button" role="tab" wire:click="switchGraphTab('all')" aria-selected="{{ $graphTab === 'all' ? 'true' : 'false' }}" class="tab {{ $graphTab === 'all' ? 'active' : '' }}">
                                        Semua
                                    </button>
                                </div>
                            </div>

                            <div class="flex flex-col gap-2.5 p-4">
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
                                        class="flex w-full items-start justify-between gap-3 rounded-lg border p-3 text-left transition-colors {{ $selectedNodeId === $node->id ? 'border-teal-500 bg-teal-950/40' : 'border-slate-800 bg-slate-900/50 hover:border-slate-600' }}"
                                    >
                                        <div class="min-w-0">
                                            <div class="flex flex-wrap items-center gap-1.5 text-[10px] uppercase tracking-wider muted mono">
                                                <span>{{ $node->graph_type }}</span>
                                                <span>·</span>
                                                <span class="text-teal-300">{{ $node->kind }}</span>
                                                @if($node->severity)
                                                    <span>·</span>
                                                    <span>{{ $node->severity }}</span>
                                                @endif
                                            </div>
                                            <p class="mt-1 truncate text-xs font-medium text-slate-100">{{ $node->label }}</p>
                                        </div>
                                        <x-jejaksa.badge :value="$nodeTone" :label="$node->status" />
                                    </button>
                                @empty
                                    <p class="py-8 text-center text-xs muted">Belum ada node pada graf ini.</p>
                                @endforelse

                                @if($selectedNode !== null)
                                    <div class="mt-2 rounded-lg border border-teal-700/70 bg-slate-950/90 p-3.5 text-xs">
                                        <div class="flex items-center justify-between gap-2">
                                            <p class="font-semibold text-teal-200">{{ $selectedNode->label }}</p>
                                            <span class="mono text-[10px] muted">{{ $selectedNode->node_key }}</span>
                                        </div>
                                        @if(! empty($selectedNode->metadata))
                                            <pre class="mt-2 max-h-40 overflow-auto rounded bg-slate-900 p-2.5 text-[11px] text-slate-300">{{ json_encode($selectedNode->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                                        @endif
                                        @php
                                            $relatedEdges = $edges->filter(fn ($edge) => $edge->source_node_id === $selectedNode->id || $edge->target_node_id === $selectedNode->id);
                                        @endphp
                                        @if($relatedEdges->isNotEmpty())
                                            <div class="mt-2.5 space-y-1 border-t border-slate-800 pt-2 text-[11px] muted">
                                                @foreach($relatedEdges as $edge)
                                                    <p class="truncate mono">
                                                        {{ $edge->source?->label }} <span class="text-teal-300">-[{{ $edge->relation }}]-></span> {{ $edge->target?->label }}
                                                    </p>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </section>

                        <section class="panel flex flex-col overflow-hidden" aria-label="Pipeline Intent dan Evidence Log">
                            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-700/80 bg-slate-950/60 px-4 pt-2">
                                <div class="flex items-center gap-5" role="tablist">
                                    <button type="button" role="tab" wire:click="switchWorkerTab('pipeline')" aria-selected="{{ $workerTab === 'pipeline' ? 'true' : 'false' }}" class="tab {{ $workerTab === 'pipeline' ? 'active' : '' }}">
                                        Pipeline Planner → Worker ({{ $mission->intents->count() }})
                                    </button>
                                    <button type="button" role="tab" wire:click="switchWorkerTab('traffic')" aria-selected="{{ $workerTab === 'traffic' ? 'true' : 'false' }}" class="tab {{ $workerTab === 'traffic' ? 'active' : '' }}">
                                        Traffic &amp; Evidence Log
                                    </button>
                                </div>
                            </div>

                            @if($workerTab === 'pipeline')
                                <div class="flex max-h-[520px] flex-col gap-3 overflow-y-auto p-4">
                                    @forelse($mission->intents as $intent)
                                        @php
                                            $intentTone = match ($intent->status) {
                                                \App\Models\ArtexIntent::COMPLETED => 'success',
                                                \App\Models\ArtexIntent::RUNNING, \App\Models\ArtexIntent::CLAIMED => 'info',
                                                \App\Models\ArtexIntent::PENDING => 'warning',
                                                \App\Models\ArtexIntent::FAILED => 'danger',
                                                default => 'neutral',
                                            };
                                        @endphp
                                        <div wire:key="artex-intent-{{ $intent->id }}" class="rounded-lg border border-slate-800 bg-slate-900/60 p-3.5 text-xs">
                                            <div class="flex items-start justify-between gap-2">
                                                <div class="min-w-0">
                                                    <p class="font-semibold text-slate-100">{{ $intent->title }}</p>
                                                    <p class="mt-0.5 text-[11px] muted mono">
                                                        Siklus #{{ $intent->cycle }} · {{ $intent->pillar }} · {{ $intent->tool_name }}
                                                        @if($intent->worker_name) · {{ $intent->worker_name }} @endif
                                                        @if($intent->duration_ms !== null) · {{ $intent->duration_ms }} ms @endif
                                                    </p>
                                                </div>
                                                <div class="flex items-center gap-1.5 shrink-0">
                                                    <x-jejaksa.badge :value="$intentTone" :label="$intent->status" />
                                                    @if($mission->status === \App\Models\ArtexMission::AWAITING_APPROVAL && $intent->status === \App\Models\ArtexIntent::PENDING && auth()->user()->can('update', $mission))
                                                        <button type="button" wire:click="skipIntent({{ $intent->id }})" class="rounded border border-slate-700 px-2 py-0.5 text-[10px] text-slate-300 hover:border-rose-400 hover:text-rose-200">
                                                            Lewati
                                                        </button>
                                                    @endif
                                                </div>
                                            </div>

                                            @if($intent->rationale)
                                                <p class="mt-2 text-[11px] text-slate-400">{{ $intent->rationale }}</p>
                                            @endif

                                            @if($intent->result_summary)
                                                <p class="mt-2 rounded bg-slate-950/70 px-2.5 py-1.5 text-[11px] text-teal-200">{{ $intent->result_summary }}</p>
                                            @endif

                                            @if($intent->toolCall?->hasil)
                                                <details class="mt-2">
                                                    <summary class="cursor-pointer text-[11px] text-link">Lihat jejak output tool</summary>
                                                    <pre class="mt-1.5 max-h-40 overflow-auto rounded bg-slate-950 p-2.5 text-[11px] text-slate-300">{{ Str::limit(($intent->toolCall->hasil['output'] ?? json_encode($intent->toolCall->hasil)), 1400) }}</pre>
                                                </details>
                                            @endif
                                        </div>
                                    @empty
                                        <p class="py-8 text-center text-xs muted">Planner belum menghasilkan intent.</p>
                                    @endforelse
                                </div>
                            @else
                                <div class="max-h-[520px] overflow-auto p-4">
                                    @forelse($mission->intents as $intent)
                                        <div wire:key="artex-traffic-{{ $intent->id }}" class="mb-2.5 rounded-lg border border-slate-800 bg-slate-950/70 p-3 text-xs">
                                            <div class="flex flex-wrap items-center justify-between gap-2 mono">
                                                <span class="font-semibold text-teal-200">{{ $intent->tool_name }}</span>
                                                <span class="text-[11px] muted">
                                                    {{ $intent->started_at?->format('H:i:s') ?? '—' }}
                                                    @if($intent->duration_ms !== null) · {{ $intent->duration_ms }} ms @endif
                                                </span>
                                            </div>
                                            <p class="mt-1 truncate mono text-[11px] text-slate-300">{{ $intent->target_url }}</p>
                                            @if($intent->toolCall?->hasil)
                                                <pre class="mt-2 max-h-36 overflow-auto rounded bg-slate-900 p-2 text-[11px] text-slate-300">{{ Str::limit(($intent->toolCall->hasil['output'] ?? json_encode($intent->toolCall->hasil)), 1000) }}</pre>
                                            @elseif($intent->error_msg)
                                                <p class="mt-1.5 text-[11px] text-rose-300">{{ $intent->error_msg }}</p>
                                            @endif
                                        </div>
                                    @empty
                                        <p class="py-8 text-center text-xs muted">Belum ada jejak request terekam.</p>
                                    @endforelse
                                </div>
                            @endif
                        </section>
                    </div>

                    @if($mission->summary)
                        <section class="panel p-5" aria-label="Ringkasan eksekutif misi ARTEX">
                            <h3 class="mb-3 text-sm font-semibold text-slate-100">Ringkasan Eksekutif ARTEX</h3>
                            <div class="chat-md text-sm text-slate-200">{!! Str::markdown($mission->summary, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                        </section>
                    @endif
                </div>
            @else
                <section class="panel empty py-20">
                    <h2 class="text-xl font-semibold">Belum ada misi ARTEX yang dipilih</h2>
                    <p>Pilih target berstatus verified di formulir atas, tentukan objektif DAST, lalu jalankan Planner → Worker untuk memetakan Asset Graph, Exploration Graph, dan temuan resmi.</p>
                </section>
            @endif
        </div>
    </div>
</div>
