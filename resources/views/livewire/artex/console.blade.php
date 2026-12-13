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
use Livewire\Attributes\On;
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

    #[On('artex-mission-new')]
    public function newMission(): void
    {
        $this->missionId = null;
        $this->selectedNodeId = null;
        $this->notice = '';
    }

    #[On('artex-mission-selected')]
    public function selectMissionFromSidebar(int $missionId): void
    {
        $this->selectMission($missionId);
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
        $this->dispatch('artex-mission-created', missionId: $mission->id);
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
            'result_summary' => 'Dilewati oleh pengguna saat tinjauan persetujuan.',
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

        $intentsByCycle = $mission
            ? $mission->intents->groupBy('cycle')
            : collect();

        return [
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
        return auth()->user()->targets()->where('status_verifikasi', Target::VERIFIED)->orderByDesc('id');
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

<div class="ai-canvas" x-data="{ inspectorOpen: false }">
    <section class="ai-main" @if($polling) wire:poll.2s @endif aria-label="Workspace ARTEX">
        <header class="ai-topbar">
            <div class="flex min-w-0 items-center gap-3">
                <div class="ai-mode-switch" role="navigation" aria-label="Mode asisten AI">
                    @can('create', App\Models\ChatSession::class)
                        <a href="{{ route('agent.chat') }}" wire:navigate class="ai-mode-pill">Chat AI</a>
                    @endcan
                    <a href="{{ route('artex.console') }}" wire:navigate class="ai-mode-pill is-active" aria-current="page">ARTEX</a>
                </div>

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
                    <span class="hidden truncate text-xs font-medium text-neutral-200 md:inline">Misi #{{ $mission->id }} · {{ $mission->target?->nama }}</span>
                    <x-jejaksa.badge :value="$missionTone" :label="$mission->status" />
                @endif
            </div>

            <div class="flex shrink-0 items-center gap-1.5">
                @if($mission !== null)
                    @if($mission->scan_id !== null)
                        <a href="{{ route('scans.show', ['record' => $mission->scan_id]) }}" wire:navigate class="ai-ghost-btn text-neutral-200">
                            <span>Buka Scan #{{ $mission->scan_id }} ({{ $syncedFindingsCount }})</span>
                        </a>
                    @endif
                    @if($mission->isActive() && auth()->user()->can('update', $mission))
                        <button type="button" wire:click="cancelMission" wire:loading.attr="disabled" class="ai-ghost-btn text-neutral-300">
                            Batalkan
                        </button>
                    @endif
                    <button
                        type="button"
                        @click="inspectorOpen = !inspectorOpen"
                        class="ai-ghost-btn"
                        :class="{ 'is-active': inspectorOpen }"
                        :aria-expanded="inspectorOpen"
                    >
                        <x-jejaksa.icon name="graph" size="13" />
                        <span>Inspector</span>
                        <span class="mono text-[11px] text-neutral-500">{{ $assetCount + $explorationCount }}</span>
                    </button>
                @endif
            </div>
        </header>

        @if($mission !== null)
            <div class="h-[1.5px] w-full bg-white/[0.05]" role="progressbar" aria-valuenow="{{ $mission->progress }}" aria-valuemin="0" aria-valuemax="100">
                <div class="h-full bg-white transition-all duration-300" style="width: {{ $mission->progress }}%"></div>
            </div>

            <div class="ai-stream">
                <div class="ai-stream-inner space-y-7">
                    @if($notice !== '')
                        <div role="status" class="flex items-center justify-between gap-3 rounded-xl border border-white/[0.09] bg-white/[0.03] px-3.5 py-2 text-xs text-neutral-200">
                            <span>{{ $notice }}</span>
                            <button type="button" wire:click="$set('notice', '')" aria-label="Tutup notifikasi">
                                <x-jejaksa.icon name="close" size="14" />
                            </button>
                        </div>
                    @endif

                    {{-- User Objective Turn --}}
                    <div class="flex flex-col items-end gap-1.5">
                        <div class="ai-user-msg whitespace-pre-wrap">{{ $mission->objective }}</div>
                        <div class="flex flex-wrap items-center justify-end gap-2 text-[11px] text-neutral-500 mono">
                            <span>{{ $mission->target?->base_url }}</span>
                            <span>·</span>
                            <span>{{ $mission->model_llm }}</span>
                            <span>·</span>
                            <span>{{ number_format($mission->tokens_used) }}/{{ number_format($mission->token_budget) }} tok</span>
                            @if(! empty($mission->deny_paths))
                                <span>·</span>
                                <span class="text-neutral-400">deny: {{ implode(', ', $mission->deny_paths) }}</span>
                            @endif
                        </div>
                    </div>

                    {{-- Claude Code-style Planner -> Worker Steps --}}
                    @if($intentsByCycle->isNotEmpty())
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-mark" aria-hidden="true">
                                <x-jejaksa.icon name="graph" size="16" />
                            </span>
                            <div class="min-w-0 flex-1 space-y-3.5">
                                @foreach($intentsByCycle as $cycleNum => $cycleIntents)
                                    <div wire:key="cycle-group-{{ $cycleNum }}" class="space-y-2">
                                        <div class="flex items-center gap-2 text-[11px] text-neutral-500">
                                            <span class="mono uppercase tracking-[0.12em] text-neutral-300">Siklus {{ $cycleNum }}/{{ $mission->max_cycles }}</span>
                                            <span>·</span>
                                            <span>{{ $cycleIntents->count() }} tool</span>
                                        </div>

                                        @foreach($cycleIntents as $intent)
                                            @php
                                                $stepDot = match ($intent->status) {
                                                    \App\Models\ArtexIntent::COMPLETED => 'bg-white',
                                                    \App\Models\ArtexIntent::RUNNING, \App\Models\ArtexIntent::CLAIMED => 'bg-neutral-200 animate-ping',
                                                    \App\Models\ArtexIntent::PENDING => 'bg-neutral-400',
                                                    default => 'bg-neutral-600',
                                                };
                                            @endphp
                                            <details wire:key="artex-intent-{{ $intent->id }}" class="ai-tool-step">
                                                <summary>
                                                    <div class="flex min-w-0 items-center gap-2.5">
                                                        <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $stepDot }}"></span>
                                                        <span class="mono text-[12px] font-medium text-white">{{ $intent->tool_name }}</span>
                                                        <span class="truncate text-neutral-400">{{ $intent->title }}</span>
                                                    </div>
                                                    <div class="flex shrink-0 items-center gap-2.5 text-[11px] mono">
                                                        @if($intent->duration_ms !== null)
                                                            <span class="text-neutral-500">{{ $intent->duration_ms }} ms</span>
                                                        @endif
                                                        <span class="text-neutral-400">{{ $intent->status }}</span>
                                                        @if($mission->status === \App\Models\ArtexMission::AWAITING_APPROVAL && $intent->status === \App\Models\ArtexIntent::PENDING && auth()->user()->can('update', $mission))
                                                            <button
                                                                type="button"
                                                                wire:click.stop="skipIntent({{ $intent->id }})"
                                                                class="rounded border border-white/[0.14] px-2 py-0.5 text-[10px] text-neutral-300 hover:border-white hover:text-white"
                                                            >
                                                                Lewati
                                                            </button>
                                                        @endif
                                                    </div>
                                                </summary>

                                                <div class="space-y-2 border-t border-white/[0.06] bg-[#070708] px-3.5 py-3 text-xs">
                                                    <p class="mono text-[11px] text-neutral-500">{{ $intent->pillar }} · {{ $intent->target_url }}@if($intent->worker_name) · {{ $intent->worker_name }}@endif</p>
                                                    @if($intent->rationale)
                                                        <p class="text-neutral-300">{{ $intent->rationale }}</p>
                                                    @endif
                                                    @if($intent->result_summary)
                                                        <p class="text-white">{{ $intent->result_summary }}</p>
                                                    @endif
                                                    @if($intent->toolCall?->hasil)
                                                        <pre class="max-h-56 overflow-auto rounded-lg border border-white/[0.06] bg-[#040405] p-3 text-[11px] leading-relaxed text-neutral-300">{{ Str::limit(($intent->toolCall->hasil['output'] ?? json_encode($intent->toolCall->hasil)), 1600) }}</pre>
                                                    @elseif($intent->error_msg)
                                                        <p class="text-neutral-200">{{ $intent->error_msg }}</p>
                                                    @endif
                                                </div>
                                            </details>
                                        @endforeach
                                    </div>
                                @endforeach

                                @if($mission->status === \App\Models\ArtexMission::AWAITING_APPROVAL && auth()->user()->can('update', $mission))
                                    <div class="rounded-xl border border-white/[0.14] bg-white/[0.03] p-4">
                                        <p class="text-xs font-medium text-white">Menunggu persetujuan sebelum Worker mengeksekusi tool</p>
                                        <p class="mt-1 text-xs text-neutral-400">Tinjau intent di atas, klik <strong>Lewati</strong> jika ada yang tidak diperlukan, lalu lanjutkan.</p>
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

                    @if($polling)
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-mark animate-pulse" aria-hidden="true">
                                <x-jejaksa.icon name="graph" size="16" />
                            </span>
                            <div class="pt-0.5 text-xs text-neutral-400">
                                @if($mission->status === \App\Models\ArtexMission::PLANNING)
                                    Planner menyusun intent siklus {{ $mission->current_cycle }}…
                                @elseif($mission->status === \App\Models\ArtexMission::RUNNING)
                                    Worker mengeksekusi tool DAST ({{ $mission->progress }}%)…
                                @else
                                    Menunggu worker queue mengambil misi…
                                @endif
                            </div>
                        </div>
                    @endif

                    @if($mission->error_msg)
                        <div role="alert" class="rounded-xl border border-white/[0.14] bg-white/[0.03] px-4 py-3 text-xs text-neutral-200">
                            {{ $mission->error_msg }}
                        </div>
                    @endif

                    @if($mission->summary)
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-mark" aria-hidden="true">
                                <x-jejaksa.icon name="graph" size="16" />
                            </span>
                            <div class="min-w-0 flex-1">
                                <div class="chat-md text-[14.5px] leading-[1.75] text-neutral-200">{!! Str::markdown($mission->summary, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                                <div class="mt-5 flex flex-wrap items-center gap-3 border-t border-white/[0.06] pt-3 text-[11px] text-neutral-500 mono">
                                    <button type="button" @click="inspectorOpen = true" class="text-link">Asset ({{ $assetCount }}) · Exploration ({{ $explorationCount }})</button>
                                    <span>·</span>
                                    <span class="text-neutral-300">{{ $mission->scan_id ? $syncedFindingsCount : $findingCount }} temuan</span>
                                    @if($mission->scan_id)
                                        <span>·</span>
                                        <a href="{{ route('scans.show', ['record' => $mission->scan_id]) }}" wire:navigate class="text-link">Scan #{{ $mission->scan_id }} →</a>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endif
                </div>
            </div>
        @else
            {{-- Editorial Left-Aligned Empty State (zero generic icon-box / pill-chip clutter) --}}
            <div class="ai-stream flex items-center">
                <div class="ai-stream-inner py-4">
                    <p class="mono text-[11px] uppercase tracking-[0.16em] text-neutral-500">ARTEX · OWASP WSTG v4.2</p>
                    <h1 class="mt-3 text-[30px] font-medium leading-[1.18] tracking-[-0.035em] text-white sm:text-[34px]">
                        Orkestrasi audit target
                    </h1>
                    <p class="mt-2.5 max-w-xl text-[14px] leading-relaxed text-neutral-400">
                        Planner memecah objektif menjadi langkah Worker non-destruktif, memetakan Asset &amp; Exploration Graph, lalu menyinkronkan temuan terverifikasi ke Jejaksa.
                    </p>

                    @can('create', \App\Models\ArtexMission::class)
                        <div class="ai-preset-list mt-9">
                            <button type="button" wire:click="applyPreset('surface')" class="ai-preset-row">
                                <div class="flex min-w-0 items-baseline gap-4">
                                    <span class="mono text-[11px] text-neutral-600">01</span>
                                    <div class="min-w-0">
                                        <p class="text-[13.5px] font-medium text-neutral-100">Audit permukaan &amp; header HTTP</p>
                                        <p class="mt-0.5 truncate mono text-[11px] text-neutral-500">check_security_headers · check_cors · check_info_disclosure</p>
                                    </div>
                                </div>
                                <span class="preset-arrow shrink-0 text-sm" aria-hidden="true">→</span>
                            </button>

                            <button type="button" wire:click="applyPreset('config')" class="ai-preset-row">
                                <div class="flex min-w-0 items-baseline gap-4">
                                    <span class="mono text-[11px] text-neutral-600">02</span>
                                    <div class="min-w-0">
                                        <p class="text-[13.5px] font-medium text-neutral-100">Konfigurasi server &amp; TLS</p>
                                        <p class="mt-0.5 truncate mono text-[11px] text-neutral-500">check_sensitive_files · check_tls · check_cors</p>
                                    </div>
                                </div>
                                <span class="preset-arrow shrink-0 text-sm" aria-hidden="true">→</span>
                            </button>

                            <button type="button" wire:click="applyPreset('runtime')" class="ai-preset-row">
                                <div class="flex min-w-0 items-baseline gap-4">
                                    <span class="mono text-[11px] text-neutral-600">03</span>
                                    <div class="min-w-0">
                                        <p class="text-[13.5px] font-medium text-neutral-100">Runtime, sesi &amp; proteksi form</p>
                                        <p class="mt-0.5 truncate mono text-[11px] text-neutral-500">check_cookie_flags · check_csrf_token · test_reflected_xss</p>
                                    </div>
                                </div>
                                <span class="preset-arrow shrink-0 text-sm" aria-hidden="true">→</span>
                            </button>
                        </div>
                    @endcan
                </div>
            </div>
        @endif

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
                        placeholder="Tulis objektif DAST untuk target terpilih…"
                        @keydown.ctrl.enter.prevent="$el.closest('form').requestSubmit()"
                        @keydown.meta.enter.prevent="$el.closest('form').requestSubmit()"
                    ></textarea>

                    @error('objective')<p class="px-1 pb-2 text-xs text-neutral-200">{{ $message }}</p>@enderror
                    @error('targetId')<p class="px-1 pb-2 text-xs text-neutral-200">{{ $message }}</p>@enderror

                    <div x-cloak x-show="openOptions" class="mb-2.5 grid gap-3 rounded-xl border border-white/[0.07] bg-[#0a0a0c] p-3 text-xs sm:grid-cols-3">
                        <div>
                            <label for="artex-cycles" class="mb-1 block text-[11px] text-neutral-400">Maksimum siklus</label>
                            <select id="artex-cycles" wire:model="maxCycles" class="!py-1.5 text-xs">
                                <option value="1">1 siklus</option>
                                <option value="2">2 siklus</option>
                                <option value="3">3 siklus</option>
                            </select>
                        </div>
                        <div>
                            <label for="artex-token-budget" class="mb-1 block text-[11px] text-neutral-400">Anggaran token</label>
                            <select id="artex-token-budget" wire:model="tokenBudget" class="!py-1.5 text-xs mono">
                                <option value="5000">5.000 token</option>
                                <option value="20000">20.000 token</option>
                                <option value="50000">50.000 token</option>
                            </select>
                        </div>
                        <div>
                            <label for="artex-deny-paths" class="mb-1 block text-[11px] text-neutral-400">Deny paths</label>
                            <input id="artex-deny-paths" type="text" wire:model="denyPathsInput" class="!py-1.5 text-xs mono" placeholder="/logout, /delete, /transfer">
                        </div>
                        <div class="flex flex-wrap items-center gap-5 pt-1 sm:col-span-3">
                            <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-neutral-300">
                                <input type="checkbox" wire:model="syncToFindings" class="h-3.5 w-3.5 rounded">
                                <span>Catat ke Scan &amp; Findings</span>
                            </label>
                            <label class="inline-flex cursor-pointer items-center gap-2 text-xs text-neutral-300">
                                <input type="checkbox" wire:model="requireApproval" class="h-3.5 w-3.5 rounded">
                                <span>Persetujuan manusia sebelum Worker jalan</span>
                            </label>
                        </div>
                    </div>

                    <div class="flex items-center justify-between gap-2 border-t border-white/[0.06] pt-2">
                        <div class="flex flex-wrap items-center gap-1 min-w-0">
                            <label for="artex-target" class="sr-only">Target berizin</label>
                            <select id="artex-target" wire:model="targetId" class="ai-ghost-select">
                                @foreach($targets as $target)
                                    <option value="{{ $target->id }}">{{ $target->nama }}</option>
                                @endforeach
                            </select>

                            <span class="h-3.5 w-px bg-white/[0.08]" aria-hidden="true"></span>

                            <label for="artex-model" class="sr-only">Model LLM</label>
                            <select id="artex-model" wire:model="modelLlm" class="ai-ghost-select mono">
                                @foreach($availableModels as $modelName)
                                    <option value="{{ $modelName }}">{{ $modelName }}</option>
                                @endforeach
                            </select>

                            <span class="h-3.5 w-px bg-white/[0.08]" aria-hidden="true"></span>

                            <button
                                type="button"
                                @click="openOptions = !openOptions"
                                class="ai-ghost-btn"
                                :class="{ 'is-active': openOptions }"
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
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" /></svg>
                            </span>
                            <span wire:loading wire:target="launchMission">
                                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle><path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4z"></path></svg>
                            </span>
                        </button>
                    </div>
                </form>
                <p class="ai-composer-note">Guardrail aktif · target verified · allowlist host · deny-path · non-destruktif</p>
            </div>
        @endcan
    </section>

    {{-- Hidden-by-default Right Inspector Drawer (opens on demand) --}}
    @if($mission !== null)
        <aside x-cloak x-show="inspectorOpen" class="ai-drawer" aria-label="Inspector Dual-Graph dan Traffic Log">
            <div class="flex items-center justify-between border-b border-white/[0.06] px-4 pt-2">
                <div class="flex items-center gap-4" role="tablist">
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
                <button type="button" @click="inspectorOpen = false" class="icon-btn !h-7 !w-7 mb-1" aria-label="Tutup inspector">
                    <x-jejaksa.icon name="close" size="14" />
                </button>
            </div>

            <div class="flex-1 space-y-2 overflow-y-auto p-3.5">
                @if($workerTab === 'traffic')
                    @forelse($mission->intents as $intent)
                        <div wire:key="artex-traffic-{{ $intent->id }}" class="rounded-xl border border-white/[0.07] bg-white/[0.02] p-3 text-xs">
                            <div class="flex items-center justify-between gap-2 mono">
                                <span class="font-medium text-white">{{ $intent->tool_name }}</span>
                                <span class="text-[10px] text-neutral-500">{{ $intent->duration_ms !== null ? $intent->duration_ms.' ms' : $intent->status }}</span>
                            </div>
                            <p class="mt-1 truncate mono text-[11px] text-neutral-400">{{ $intent->target_url }}</p>
                            @if($intent->toolCall?->hasil)
                                <pre class="mt-2 max-h-36 overflow-auto rounded-lg bg-[#040405] p-2 text-[11px] text-neutral-300">{{ Str::limit(($intent->toolCall->hasil['output'] ?? json_encode($intent->toolCall->hasil)), 900) }}</pre>
                            @elseif($intent->error_msg)
                                <p class="mt-1.5 text-[11px] text-neutral-200">{{ $intent->error_msg }}</p>
                            @endif
                        </div>
                    @empty
                        <p class="py-10 text-center text-xs text-neutral-500">Belum ada jejak request.</p>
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
                            class="flex w-full items-start justify-between gap-2.5 rounded-xl border p-2.5 text-left transition-colors {{ $selectedNodeId === $node->id ? 'border-white/[0.24] bg-white/[0.06]' : 'border-white/[0.06] bg-white/[0.02] hover:border-white/[0.14]' }}"
                        >
                            <div class="min-w-0">
                                <p class="mono text-[10px] uppercase tracking-wider text-neutral-500">{{ $node->kind }}@if($node->severity) · {{ $node->severity }}@endif</p>
                                <p class="mt-0.5 truncate text-xs font-medium text-neutral-100">{{ $node->label }}</p>
                            </div>
                            <x-jejaksa.badge :value="$nodeTone" :label="$node->status" />
                        </button>
                    @empty
                        <p class="py-10 text-center text-xs text-neutral-500">Belum ada node pada graf ini.</p>
                    @endforelse

                    @if($selectedNode !== null)
                        <div class="rounded-xl border border-white/[0.14] bg-[#060607] p-3 text-xs">
                            <p class="font-medium text-white">{{ $selectedNode->label }}</p>
                            <p class="mt-0.5 mono text-[10px] text-neutral-500">{{ $selectedNode->node_key }}</p>
                            @if(! empty($selectedNode->metadata))
                                <pre class="mt-2 max-h-40 overflow-auto rounded-lg bg-[#030304] p-2.5 text-[11px] text-neutral-300">{{ json_encode($selectedNode->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                            @endif
                            @php
                                $relatedEdges = $edges->filter(fn ($edge) => $edge->source_node_id === $selectedNode->id || $edge->target_node_id === $selectedNode->id);
                            @endphp
                            @if($relatedEdges->isNotEmpty())
                                <div class="mt-2 space-y-1 border-t border-white/[0.06] pt-2 text-[10px] text-neutral-500 mono">
                                    @foreach($relatedEdges as $edge)
                                        <p class="truncate">{{ $edge->source?->label }} <span class="text-white">-[{{ $edge->relation }}]-></span> {{ $edge->target?->label }}</p>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                @endif
            </div>

            <div class="border-t border-white/[0.06] px-4 py-2.5 text-[11px] text-neutral-500 mono">
                <div class="flex items-center justify-between">
                    <span>Token</span>
                    <span class="text-neutral-200">{{ $tokenPercent }}%</span>
                </div>
                <div class="mt-1.5 h-1 w-full overflow-hidden rounded-full bg-white/[0.07]">
                    <div class="h-full rounded-full bg-white" style="width: {{ $tokenPercent }}%"></div>
                </div>
            </div>
        </aside>
    @endif
</div>
