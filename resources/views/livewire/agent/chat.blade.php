<?php

use App\Actions\GenerateReport;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Finding;
use App\Models\Report;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Services\Agent\SessionDualGraph;
use App\Services\Agent\StartAgentTurn;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Parser\MarkdownParser;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public ?int $sessionId = null;

    public int $targetId = 0;

    public string $prompt = '';

    public string $newSessionModel = '';

    public string $activeTab = 'chat';

    public string $denyPathsInput = '/logout, /delete, /transfer';

    /** @var list<string> */
    public array $selectedSteps = [];

    public string $notice = '';

    public bool $graphOpen = false;

    public string $graphFilter = 'all';

    public function mount(): void
    {
        $this->newSessionModel = config('demo.default_model');
        $this->targetId = (int) $this->scannableTargets()->value('id');
        $this->sessionId = (int) ($this->sessions()->value('id') ?: 0) ?: null;
        $this->syncSessionContext();
    }

    #[On('agent-session-selected')]
    public function selectSession(int $sessionId): void
    {
        abort_unless($this->sessions()->whereKey($sessionId)->exists(), 404);

        $this->sessionId = $sessionId;
        $this->activeTab = 'chat';
        $this->notice = '';
        $this->syncSessionContext();
    }

    #[On('agent-session-new')]
    public function startSession(): void
    {
        $this->authorize('create', ChatSession::class);

        $model = config('llm.model');
        if (config('demo.enabled')) {
            $model = $this->validate([
                'newSessionModel' => ['required', Rule::in(array_keys(config('demo.models')))],
            ])['newSessionModel'];
        }

        $session = auth()->user()->chatSessions()->create([
            'model_llm' => $model,
            'deny_paths' => $this->parsedDenyPaths(),
        ]);

        $this->sessionId = $session->id;
        $this->prompt = '';
        $this->activeTab = 'chat';
        $this->selectedSteps = [];
        $this->notice = '';
        $this->syncSessionContext();

        $this->dispatch('agent-session-created', sessionId: $this->sessionId);
    }

    public function switchTab(string $tab): void
    {
        if (in_array($tab, ['chat', 'progress', 'findings', 'reports'], true)) {
            $this->activeTab = $tab;
        }
    }

    public function applyPreset(string $preset): void
    {
        $this->prompt = match ($preset) {
            'surface' => '/plan Periksa header keamanan HTTP, flag cookie sesi, kebijakan CORS, dan kebocoran informasi server.',
            'config' => '/plan Audit konfigurasi server target: berkas sensitif terbuka, konfigurasi TLS/sertifikat, dan CORS.',
            'runtime' => '/plan Uji proteksi runtime aplikasi: token CSRF pada form, flag keamanan cookie, dan potensi reflected XSS.',
            default => $this->prompt,
        };
    }

    public function toggleGraph(): void
    {
        $this->graphOpen = ! $this->graphOpen;
    }

    public function setGraphFilter(string $filter): void
    {
        if (in_array($filter, ['all', 'asset', 'exploration'], true)) {
            $this->graphFilter = $filter;
        }
    }

    public function cancelTurn(StartAgentTurn $agent): void
    {
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $agent->cancel(auth()->user(), $session);
        $this->selectedSteps = [];
        $this->notice = 'Permintaan AI dan pemindaian aktif dibatalkan.';
    }

    public function send(StartAgentTurn $agent): void
    {
        $this->notice = '';
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $trimmed = trim($this->prompt);

        if (preg_match('/^\/(?:graf|graph)\b/i', $trimmed) === 1) {
            $this->graphOpen = true;
            $this->prompt = '';
            $this->notice = 'Panel Dual-Graph (Asset & Exploration Graph) dibuka.';

            return;
        }

        if (preg_match('/^\/scan\b/i', $trimmed) === 1) {
            $this->prompt = '';
            $this->redirectRoute('scans.create', navigate: true);

            return;
        }

        if (preg_match('/^\/deny(?:\s+(.*))?$/i', $trimmed, $denyMatches) === 1) {
            $rawPaths = trim((string) ($denyMatches[1] ?? ''));

            if ($rawPaths !== '') {
                $this->denyPathsInput = $rawPaths;
                $parsed = $this->parsedDenyPaths();
                $session->update(['deny_paths' => $parsed]);
                $this->denyPathsInput = implode(', ', $session->fresh()->activeDenyPaths());
                $this->notice = 'Daftar deny-path diperbarui: '.($this->denyPathsInput !== '' ? $this->denyPathsInput : '(kosong)').'.';
            } else {
                $this->notice = 'Daftar deny-path aktif: '.implode(', ', $session->activeDenyPaths()).'. Gunakan /deny /logout, /delete untuk mengubah.';
            }

            $this->prompt = '';

            return;
        }

        $effectiveTargetId = $this->targetId > 0 ? $this->targetId : (int) $session->target_id;

        if ($effectiveTargetId <= 0) {
            throw ValidationException::withMessages([
                'targetId' => 'Belum ada target terverifikasi milik Anda. Tambahkan target terlebih dahulu di halaman Target.',
            ]);
        }

        $target = Target::query()->find($effectiveTargetId);

        if ($target === null) {
            throw ValidationException::withMessages([
                'targetId' => 'Target yang dipilih tidak ditemukan. Tambahkan atau pilih target terverifikasi milik Anda.',
            ]);
        }

        $session->update(['deny_paths' => $this->parsedDenyPaths()]);

        $agent->handle(auth()->user(), $session, $target, $this->prompt, null, requireApproval: true);

        $this->prompt = '';
        $this->targetId = $target->id;
        $this->syncSessionContext();
    }

    public function approvePlan(StartAgentTurn $agent): void
    {
        $this->notice = '';
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $session->update(['deny_paths' => $this->parsedDenyPaths()]);

        $scan = $agent->approvePlan(auth()->user(), $session, $this->selectedSteps);
        $this->syncSessionContext();

        $this->notice = $scan !== null
            ? "Rencana disetujui. Scan #{$scan->id} berjalan melalui mesin scan Jejaksa."
            : 'Rencana disetujui dan sedang diproses.';
    }

    public function rejectPlan(StartAgentTurn $agent): void
    {
        $this->notice = '';
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $agent->rejectPlan(auth()->user(), $session);
        $this->selectedSteps = [];
        $this->notice = 'Rencana pemeriksaan ditolak. Tidak ada tool yang dijalankan.';
    }

    public function retestScan(int $scanId, StartAgentTurn $agent): void
    {
        $this->notice = '';
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $scan = $session->scans()->with(['target', 'scanProfile'])->findOrFail($scanId);
        abort_unless(in_array($scan->status, [Scan::COMPLETED, Scan::FAILED, Scan::CANCELLED], true), 422);

        Gate::authorize('create', [Scan::class, $scan->target]);

        if (! $scan->scanProfile->isVisibleTo(auth()->user())) {
            throw ValidationException::withMessages(['scan' => ScanProfile::NOT_REUSABLE]);
        }

        $new = $agent->startSessionScan(
            auth()->user(),
            $session,
            $scan->scan_profile_id,
            $scan->target_test_account_id,
            $scan->status === Scan::COMPLETED ? $scan : null,
        );

        $this->activeTab = 'progress';
        $this->notice = "Uji ulang Scan #{$new->id} dijadwalkan pada sesi ini.";
    }

    public function cancelScan(int $scanId): void
    {
        $this->notice = '';
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $scan = $session->scans()->findOrFail($scanId);
        $this->authorize('update', $scan);

        // Conditional update: a scan that finishes at the same moment is never overwritten.
        // A running agent turn for this scan sees the new status and stops (AgentLoop::cancelled()).
        $cancelled = Scan::query()->whereKey($scan->id)
            ->whereIn('status', [Scan::QUEUED, Scan::RUNNING])
            ->update(['status' => Scan::CANCELLED, 'finished_at' => now()]);

        $this->notice = $cancelled > 0
            ? "Scan #{$scan->id} dibatalkan."
            : "Scan #{$scan->id} sudah selesai, jadi tidak dibatalkan.";
    }

    public function generateSessionReport(int $scanId, GenerateReport $generate): void
    {
        $this->notice = '';
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $scan = $session->scans()->with('target')->findOrFail($scanId);
        $report = $generate->handle(auth()->user(), $scan);

        $this->activeTab = 'reports';
        $this->notice = "Laporan v{$report->versi} dibuat untuk Scan #{$scan->id}.";
    }

    public function with(): array
    {
        $session = $this->currentSession();
        $messages = $session
            ? $session->chatMessages()->with(['toolCalls.tool'])->oldest('id')->get()
            : collect();

        $scans = $session
            ? $session->scans()
                ->with(['scanProfile', 'toolCalls.tool', 'reports'])
                ->withCount(['findings', 'reports'])
                ->latest('id')
                ->get()
            : collect();

        $scanIds = $scans->pluck('id');

        $findings = $scanIds->isNotEmpty()
            ? Finding::query()
                ->with(['vulnerabilityType', 'scan'])
                ->whereIn('scan_id', $scanIds)
                ->latest('id')
                ->get()
            : collect();

        $reports = $scanIds->isNotEmpty()
            ? Report::query()
                ->with(['scan'])
                ->whereIn('scan_id', $scanIds)
                ->latest('id')
                ->get()
            : collect();

        $busy = $session ? StartAgentTurn::isBusy($session) : false;
        $hasRunningScan = $scans->contains(
            fn (Scan $scan): bool => in_array($scan->status, [Scan::QUEUED, Scan::RUNNING], true)
        );

        if ($session && $session->hasPendingPlan() && $this->selectedSteps === []) {
            $this->syncPendingSteps($session);
        }

        $dualGraph = $session
            ? app(SessionDualGraph::class)->build($session, $scans, $findings)
            : [
                'asset_nodes' => [],
                'exploration_nodes' => [],
                'edges' => [],
                'counts' => ['asset' => 0, 'exploration' => 0, 'findings' => 0, 'edges' => 0],
            ];

        $graphNodes = match ($this->graphFilter) {
            'asset' => $dualGraph['asset_nodes'],
            'exploration' => $dualGraph['exploration_nodes'],
            default => array_merge($dualGraph['asset_nodes'], $dualGraph['exploration_nodes']),
        };

        return [
            'targets' => $this->scannableTargets()->get(),
            'session' => $session,
            'messages' => $messages,
            'scans' => $scans,
            'findings' => $findings,
            'reports' => $reports,
            'dualGraph' => $dualGraph,
            'graphNodes' => $graphNodes,
            'codeBlocks' => $this->codeBlocks($messages),
            'busy' => $busy,
            'polling' => $busy || $hasRunningScan,
        ];
    }

    private function syncSessionContext(): void
    {
        $session = $this->currentSession();

        if ($session === null) {
            $this->selectedSteps = [];

            return;
        }

        if ($session->target_id !== null) {
            $this->targetId = $session->target_id;
        } elseif ($this->targetId <= 0) {
            $this->targetId = (int) $this->scannableTargets()->value('id');
        }

        $this->denyPathsInput = implode(', ', $session->activeDenyPaths());
        $this->syncPendingSteps($session);
    }

    private function syncPendingSteps(ChatSession $session): void
    {
        if (! $session->hasPendingPlan()) {
            $this->selectedSteps = [];

            return;
        }

        $this->selectedSteps = collect($session->pending_plan['steps'] ?? [])
            ->filter(fn (array $step): bool => (bool) ($step['approved'] ?? false))
            ->pluck('id')
            ->map(fn ($id): string => (string) $id)
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function parsedDenyPaths(): array
    {
        return array_values(array_filter(array_map(
            'trim',
            preg_split('/[\r\n,]+/', $this->denyPathsInput) ?: [],
        )));
    }

    /**
     * @param  iterable<ChatMessage>  $messages
     * @return list<array{language: string, code: string}>
     */
    private function codeBlocks(iterable $messages): array
    {
        $blocks = [];
        $parser = null;

        foreach ($messages as $message) {
            if ($message->role !== 'user' || (! str_contains($message->isi, '```') && ! str_contains($message->isi, '~~~'))) {
                continue;
            }

            $parser ??= new MarkdownParser((new Environment)->addExtension(new CommonMarkCoreExtension));
            foreach ($parser->parse($message->isi)->iterator() as $node) {
                if ($node instanceof FencedCode) {
                    $blocks[] = [
                        'language' => ($node->getInfoWords()[0] ?? '') ?: 'Teks',
                        'code' => $node->getLiteral(),
                    ];
                }
            }
        }

        return $blocks;
    }

    private function sessions()
    {
        return auth()->user()->chatSessions()->latest('id');
    }

    private function scannableTargets()
    {
        return auth()->user()->targets()->where('status_verifikasi', Target::VERIFIED)->orderByDesc('id');
    }

    private function currentSession(): ?ChatSession
    {
        if ($this->sessionId === null) {
            return null;
        }

        $session = ChatSession::query()->with('target')->find($this->sessionId);

        if ($session === null || auth()->user()->cannot('view', $session)) {
            return null;
        }

        return $session;
    }
}; ?>

<div class="ai-canvas" x-data="{ codeOpen: false, guardOpen: false }">
    <section class="ai-main" aria-label="Ruang obrolan asisten AI">
        <header class="ai-topbar">
            <div class="flex min-w-0 items-center gap-3">
                @if($session)
                    <span class="truncate text-xs font-medium text-white">{{ $session->judul ?? 'Sesi #'.$session->id }}</span>
                    @if($session->target)
                        <span class="hidden truncate mono text-[11px] text-neutral-500 sm:inline">· {{ $session->target->nama }}</span>
                    @endif
                @else
                    <span class="text-xs font-medium text-neutral-200">Chat AI</span>
                @endif

                @if($busy)
                    <x-jejaksa.badge value="warning" label="Memproses…" />
                    <button type="button" wire:click="cancelTurn" class="ai-ghost-btn text-xs">Batalkan</button>
                @endif
            </div>

            <div class="flex shrink-0 items-center gap-1.5">
                @if($session)
                    <div class="ai-mode-switch" role="tablist" aria-label="Panel sesi AI">
                        <button type="button" role="tab" wire:click="switchTab('chat')" aria-selected="{{ $activeTab === 'chat' ? 'true' : 'false' }}" class="ai-mode-pill {{ $activeTab === 'chat' ? 'is-active' : '' }}">Chat</button>
                        <button type="button" role="tab" wire:click="switchTab('progress')" aria-selected="{{ $activeTab === 'progress' ? 'true' : 'false' }}" class="ai-mode-pill {{ $activeTab === 'progress' ? 'is-active' : '' }}">
                            Progres <span class="mono text-[10px] text-neutral-500">{{ $scans->count() }}</span>
                        </button>
                        <button type="button" role="tab" wire:click="switchTab('findings')" aria-selected="{{ $activeTab === 'findings' ? 'true' : 'false' }}" class="ai-mode-pill {{ $activeTab === 'findings' ? 'is-active' : '' }}">
                            Temuan <span class="mono text-[10px] text-neutral-500">{{ $findings->count() }}</span>
                        </button>
                        <button type="button" role="tab" wire:click="switchTab('reports')" aria-selected="{{ $activeTab === 'reports' ? 'true' : 'false' }}" class="ai-mode-pill {{ $activeTab === 'reports' ? 'is-active' : '' }}">
                            Laporan <span class="mono text-[10px] text-neutral-500">{{ $reports->count() }}</span>
                        </button>
                    </div>
                @endif

                @can('scans.run')
                    <a href="{{ route('scans.create') }}" wire:navigate class="ai-ghost-btn" title="Buka wizard scan cepat">
                        <x-jejaksa.icon name="scan" size="13" />
                        <span>Scan cepat</span>
                    </a>
                @endcan

                @can('create', App\Models\ChatSession::class)
                    @if(config('demo.enabled'))
                        <div>
                            <label for="agent-demo-model" class="sr-only">Model sesi baru</label>
                            <select id="agent-demo-model" wire:model="newSessionModel" class="ai-ghost-select">
                                @foreach(config('demo.models') as $id => $label)
                                    <option value="{{ $id }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('newSessionModel')
                                <p role="alert" class="mt-1 text-[11px] text-neutral-200">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                @endcan

                @if($session)
                    <button
                        type="button"
                        wire:click="toggleGraph"
                        class="ai-ghost-btn {{ $graphOpen ? 'is-active' : '' }}"
                        aria-expanded="{{ $graphOpen ? 'true' : 'false' }}"
                        title="Buka Dual-Graph (atau ketik /graf)"
                    >
                        <x-jejaksa.icon name="graph" size="13" />
                        <span>Graf</span>
                        <span class="mono text-[11px] text-neutral-500">{{ $dualGraph['counts']['asset'] + $dualGraph['counts']['exploration'] }}</span>
                    </button>
                @endif

                <button
                    type="button"
                    @click="codeOpen = !codeOpen"
                    class="ai-ghost-btn"
                    :class="{ 'is-active': codeOpen }"
                    :aria-expanded="codeOpen"
                >
                    <x-jejaksa.icon name="code" size="13" />
                    <span>Kode</span>
                    <span class="mono text-[11px] text-neutral-500">{{ count($codeBlocks) }}</span>
                </button>
            </div>
        </header>

        @if($notice !== '')
            <div role="status" class="border-b border-white/[0.06] bg-white/[0.03] px-5 py-2 text-xs text-neutral-200">
                {{ $notice }}
            </div>
        @endif

        @if($session === null)
            <div class="ai-stream flex items-center">
                <div class="ai-stream-inner py-8">
                    <p class="mono text-[11px] uppercase tracking-[0.16em] text-neutral-500">Jejaksa · Asisten DAST</p>
                    <h2 class="mt-3 text-[30px] font-medium leading-[1.18] tracking-[-0.035em] text-white">Mulai sesi pengujian</h2>
                    <p class="mt-2.5 max-w-md text-[14px] leading-relaxed text-neutral-400">Satu sesi terhubung ke satu target dan mencatat seluruh progres scan, temuan, serta laporan di satu layar.</p>

                    @if($targets->isEmpty())
                        <div role="status" class="mt-6 max-w-lg rounded-xl border border-white/[0.1] bg-white/[0.03] p-4">
                            <p class="text-sm font-medium text-white">Belum ada target terverifikasi untuk dipindai</p>
                            <p class="mt-1 text-xs leading-relaxed text-neutral-400">Tambahkan target milik Anda terlebih dahulu agar AI dapat mengusulkan rencana pengujian dan menjalankan scan.</p>
                            <a href="{{ route('targets.index') }}" wire:navigate class="btn-primary mt-3 inline-flex text-xs">
                                <x-jejaksa.icon name="target" size="14" />Kelola Target
                            </a>
                        </div>
                    @endif

                    <div class="mt-6 flex flex-wrap items-center gap-2.5">
                        @can('create', App\Models\ChatSession::class)
                            <button wire:click="startSession" wire:loading.attr="disabled" type="button" class="btn-primary text-xs">
                                <x-jejaksa.icon name="plus" size="14" />Sesi baru
                            </button>
                        @endcan
                        @can('scans.run')
                            <a href="{{ route('scans.create') }}" wire:navigate class="btn-secondary text-xs">
                                <x-jejaksa.icon name="scan" size="14" />Scan cepat
                            </a>
                        @endcan
                    </div>
                </div>
            </div>
        @elseif($activeTab === 'progress')
            <div @if($polling) wire:poll.3s @endif class="ai-stream" aria-label="Progres pemindaian sesi">
                <div class="ai-stream-inner space-y-5">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/[0.06] pb-4">
                        <div>
                            <p class="mono text-[11px] uppercase tracking-[0.14em] text-neutral-500">Progres Sesi</p>
                            <h2 class="mt-1 text-lg font-medium text-white">{{ $session->target?->nama ?? 'Belum terikat ke target' }}</h2>
                        </div>
                        <a href="{{ route('scans.create') }}" wire:navigate class="btn-secondary text-xs">
                            <x-jejaksa.icon name="scan" size="13" />Scan cepat
                        </a>
                    </div>

                    @error('scan')
                        <div role="alert" class="rounded-xl border border-white/[0.14] bg-white/[0.04] px-3.5 py-2.5 text-xs text-neutral-200">{{ $message }}</div>
                    @enderror

                    @forelse($scans as $scan)
                        <div wire:key="session-scan-{{ $scan->id }}" class="rounded-xl border border-white/[0.08] bg-[#101012] p-4">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="mono text-xs font-medium text-white">Scan #{{ $scan->id }}</span>
                                        <x-jejaksa.badge :value="$scan->status" />
                                        @if($scan->retest_of_id)
                                            <span class="mono rounded border border-white/[0.1] px-1.5 py-0.5 text-[10px] text-neutral-300">Uji ulang #{{ $scan->retest_of_id }}</span>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-xs text-neutral-400">
                                        {{ $scan->scanProfile?->nama ?? 'Profil scan' }} · {{ $scan->findings_count }} temuan · {{ $scan->created_at?->diffForHumans() }}
                                    </p>
                                </div>

                                <div class="flex flex-wrap items-center gap-1.5">
                                    @if(in_array($scan->status, [\App\Models\Scan::QUEUED, \App\Models\Scan::RUNNING], true))
                                        <button type="button" wire:click="cancelScan({{ $scan->id }})" class="ai-ghost-btn text-xs">Batalkan</button>
                                    @elseif($scan->status === \App\Models\Scan::COMPLETED)
                                        <button type="button" wire:click="retestScan({{ $scan->id }})" class="ai-ghost-btn text-xs">Uji ulang</button>
                                        <button type="button" wire:click="generateSessionReport({{ $scan->id }})" class="ai-ghost-btn text-xs">Buat laporan</button>
                                    @endif
                                    <a href="{{ route('scans.show', ['record' => $scan->id]) }}" wire:navigate class="ai-ghost-btn text-xs">Detail</a>
                                </div>
                            </div>

                            <div class="mt-3">
                                <div class="flex items-center justify-between text-[11px] text-neutral-400">
                                    <span>Kemajuan</span>
                                    <span class="mono text-neutral-200">{{ $scan->progress }}%</span>
                                </div>
                                <div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-white/[0.07]">
                                    <div class="h-full rounded-full bg-white transition-all duration-300" style="width: {{ max(0, min(100, (int) $scan->progress)) }}%"></div>
                                </div>
                            </div>

                            @if($scan->toolCalls->isNotEmpty())
                                <div class="mt-3 space-y-1.5 border-t border-white/[0.06] pt-3">
                                    @foreach($scan->toolCalls as $toolCall)
                                        <div wire:key="scan-tc-{{ $toolCall->id }}" class="flex items-start justify-between gap-3 text-xs">
                                            <div class="min-w-0">
                                                <span class="mono text-neutral-300">{{ $toolCall->tool?->nama ?? 'tool' }}</span>
                                                @if($detail = $toolCall->ranWith())
                                                    <p class="mono truncate text-[11px] text-neutral-500" title="{{ $detail }}">{{ $detail }}</p>
                                                @endif
                                            </div>
                                            <span class="mono shrink-0 text-[11px] text-neutral-500">{{ $toolCall->status }}</span>
                                        </div>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @empty
                        <div class="rounded-xl border border-white/[0.07] bg-white/[0.02] p-6 text-center">
                            <p class="text-sm text-neutral-300">Belum ada scan pada sesi ini.</p>
                            <p class="mt-1 text-xs text-neutral-500">Kirim permintaan di tab Chat lalu setujui rencana AI untuk menjalankan scan pertama.</p>
                        </div>
                    @endforelse
                </div>
            </div>
        @elseif($activeTab === 'findings')
            <div @if($polling) wire:poll.3s @endif class="ai-stream" aria-label="Temuan keamanan sesi">
                <div class="ai-stream-inner space-y-4">
                    <div class="border-b border-white/[0.06] pb-4">
                        <p class="mono text-[11px] uppercase tracking-[0.14em] text-neutral-500">Temuan Sesi</p>
                        <h2 class="mt-1 text-lg font-medium text-white">{{ $findings->count() }} temuan tercatat</h2>
                    </div>

                    @forelse($findings as $finding)
                        <div wire:key="session-finding-{{ $finding->id }}" class="rounded-xl border border-white/[0.08] bg-[#101012] p-4">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 flex-1">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <x-jejaksa.badge :value="$finding->severity" />
                                        <x-jejaksa.badge :value="$finding->status" />
                                        <span class="mono text-[11px] text-neutral-500">Scan #{{ $finding->scan_id }}</span>
                                    </div>
                                    <h3 class="mt-2 text-sm font-medium text-white">{{ $finding->vulnerabilityType?->nama ?? 'Temuan keamanan' }}</h3>
                                    <p class="mt-0.5 truncate mono text-[11px] text-neutral-400">{{ $finding->url_terdampak }}</p>
                                    @if($finding->proof)
                                        <p class="mt-2 text-xs leading-relaxed text-neutral-400">{{ \Illuminate\Support\Str::limit($finding->proof, 220) }}</p>
                                    @endif
                                </div>
                                <a href="{{ route('findings.show', ['record' => $finding->id]) }}" wire:navigate class="ai-ghost-btn shrink-0 text-xs">Tinjau</a>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl border border-white/[0.07] bg-white/[0.02] p-6 text-center">
                            <p class="text-sm text-neutral-300">Belum ada temuan pada sesi ini.</p>
                            <p class="mt-1 text-xs text-neutral-500">Temuan dari setiap scan yang disetujui akan muncul otomatis di sini.</p>
                        </div>
                    @endforelse
                </div>
            </div>
        @elseif($activeTab === 'reports')
            <div @if($polling) wire:poll.3s @endif class="ai-stream" aria-label="Laporan sesi">
                <div class="ai-stream-inner space-y-5">
                    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-white/[0.06] pb-4">
                        <div>
                            <p class="mono text-[11px] uppercase tracking-[0.14em] text-neutral-500">Laporan Sesi</p>
                            <h2 class="mt-1 text-lg font-medium text-white">{{ $reports->count() }} laporan tersimpan</h2>
                        </div>

                        @php
                            $latestCompletedScan = $scans->firstWhere('status', \App\Models\Scan::COMPLETED);
                        @endphp
                        @if($latestCompletedScan)
                            <button type="button" wire:click="generateSessionReport({{ $latestCompletedScan->id }})" class="btn-primary text-xs">
                                <x-jejaksa.icon name="file" size="13" />Buat laporan (Scan #{{ $latestCompletedScan->id }})
                            </button>
                        @endif
                    </div>

                    @forelse($reports as $report)
                        <div wire:key="session-report-{{ $report->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-white/[0.08] bg-[#101012] p-4">
                            <div>
                                <p class="text-sm font-medium text-white">Laporan v{{ $report->versi }} · Scan #{{ $report->scan_id }}</p>
                                <p class="mt-0.5 text-xs text-neutral-500">Dibuat {{ $report->created_at?->diffForHumans() }}</p>
                            </div>
                            <div class="flex items-center gap-1.5">
                                <a href="{{ route('reports.show', ['record' => $report->id]) }}" wire:navigate class="ai-ghost-btn text-xs">Buka &amp; Unduh</a>
                            </div>
                        </div>
                    @empty
                        <div class="rounded-xl border border-white/[0.07] bg-white/[0.02] p-6 text-center">
                            <p class="text-sm text-neutral-300">Belum ada laporan untuk sesi ini.</p>
                            <p class="mt-1 text-xs text-neutral-500">Selesaikan minimal satu scan di sesi ini, lalu klik Buat laporan.</p>
                        </div>
                    @endforelse
                </div>
            </div>
        @else
            <div @if($polling) wire:poll.3s @endif class="ai-stream" aria-label="Riwayat percakapan">
                <div class="ai-stream-inner space-y-7">
                    @if($targets->isEmpty() && $session->target === null)
                        <div role="status" class="rounded-xl border border-white/[0.1] bg-white/[0.03] p-4">
                            <p class="text-sm font-medium text-white">Belum ada target terverifikasi</p>
                            <p class="mt-1 text-xs leading-relaxed text-neutral-400">Anda perlu menambahkan target yang diizinkan terlebih dahulu sebelum dapat menjalankan pengujian AI.</p>
                            <a href="{{ route('targets.index') }}" wire:navigate class="btn-secondary mt-3 inline-flex text-xs">
                                <x-jejaksa.icon name="target" size="13" />Buka halaman Target
                            </a>
                        </div>
                    @endif

                    @forelse($messages as $message)
                        @if($message->role === 'user')
                            <div wire:key="chat-msg-{{ $message->id }}" class="flex flex-col items-end">
                                <div class="ai-user-msg whitespace-pre-wrap">{{ $message->isi }}</div>
                            </div>
                        @else
                            <div wire:key="chat-msg-{{ $message->id }}" class="ai-assistant-row">
                                <span class="ai-assistant-mark" aria-hidden="true">
                                    <x-jejaksa.icon name="sparkles" size="15" />
                                </span>
                                <div class="min-w-0 flex-1 space-y-3">
                                    @if($message->isi !== '')
                                        {{-- LLM output is untrusted: raw HTML is stripped and unsafe links dropped before rendering. --}}
                                        <div class="chat-md text-[14.5px] leading-[1.75] text-neutral-200">{!! \Illuminate\Support\Str::markdown($message->isi, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                                    @endif

                                    @foreach($message->toolCalls as $toolCall)
                                        <details wire:key="chat-tool-{{ $toolCall->id }}" class="ai-tool-step">
                                            <summary>
                                                <div class="flex min-w-0 items-center gap-2.5">
                                                    <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $toolCall->status === 'success' ? 'bg-white' : ($toolCall->status === 'failed' ? 'bg-neutral-500' : 'bg-neutral-300') }}"></span>
                                                    <span class="mono text-[12px] font-medium text-white">tool · {{ $toolCall->tool?->nama ?? '—' }}</span>
                                                    @if($detail = $toolCall->ranWith())
                                                        <span class="mono min-w-0 truncate text-[11px] text-neutral-500" title="{{ $detail }}">{{ $detail }}</span>
                                                    @endif
                                                </div>
                                                <span class="mono text-[11px] text-neutral-500">({{ $toolCall->status }})</span>
                                            </summary>
                                            @if($toolCall->hasil)
                                                <div class="border-t border-white/[0.06] bg-[#070708] p-3">
                                                    <pre class="max-h-56 overflow-auto whitespace-pre-wrap text-[11px] leading-relaxed text-neutral-300">{{ \Illuminate\Support\Str::limit(($toolCall->hasil['output'] ?? json_encode($toolCall->hasil)), 1200) }}</pre>
                                                </div>
                                            @endif
                                        </details>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @empty
                        <div class="py-8">
                            <p class="mono text-[11px] uppercase tracking-[0.16em] text-neutral-500">Jejaksa · OWASP WSTG v4.2</p>
                            <h2 class="mt-3 text-[28px] font-medium leading-[1.16] tracking-[-0.035em] text-white">Mulai pemeriksaan target</h2>
                            <p class="mt-2.5 max-w-lg text-[14px] leading-relaxed text-neutral-400">AI akan menyusun rencana tool terlebih dahulu. Tidak ada pengujian berjalan sebelum Anda menyetujuinya.</p>

                            <div class="ai-preset-list mt-7">
                                <button type="button" wire:click="applyPreset('surface')" class="ai-preset-row">
                                    <span class="ai-preset-index">01</span>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-[13.5px] font-medium text-neutral-100">Audit permukaan &amp; header HTTP</p>
                                        <p class="mt-0.5 mono text-[11px] text-neutral-500">check_security_headers · check_cors · check_info_disclosure</p>
                                    </div>
                                    <span class="ai-preset-arrow" aria-hidden="true">→</span>
                                </button>
                                <button type="button" wire:click="applyPreset('config')" class="ai-preset-row">
                                    <span class="ai-preset-index">02</span>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-[13.5px] font-medium text-neutral-100">Konfigurasi server &amp; TLS</p>
                                        <p class="mt-0.5 mono text-[11px] text-neutral-500">check_sensitive_files · check_tls · check_cors</p>
                                    </div>
                                    <span class="ai-preset-arrow" aria-hidden="true">→</span>
                                </button>
                                <button type="button" wire:click="applyPreset('runtime')" class="ai-preset-row">
                                    <span class="ai-preset-index">03</span>
                                    <div class="min-w-0 flex-1">
                                        <p class="text-[13.5px] font-medium text-neutral-100">Runtime, sesi &amp; proteksi form</p>
                                        <p class="mt-0.5 mono text-[11px] text-neutral-500">check_cookie_flags · check_csrf_token · test_reflected_xss</p>
                                    </div>
                                    <span class="ai-preset-arrow" aria-hidden="true">→</span>
                                </button>
                            </div>
                        </div>
                    @endforelse

                    @if($session->hasPendingPlan())
                        <div class="rounded-xl border border-white/[0.14] bg-[#111114] p-4" aria-label="Persetujuan rencana pemeriksaan AI">
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <p class="mono text-[10px] uppercase tracking-[0.14em] text-neutral-400">Menunggu Persetujuan Client</p>
                                    <h3 class="mt-1 text-sm font-medium text-white">Rencana pemeriksaan yang diusulkan AI</h3>
                                    <p class="mt-0.5 text-xs text-neutral-400">Belum ada tool yang berjalan. Pilih langkah yang ingin disetujui lalu tekan Setujui &amp; Jalankan.</p>
                                </div>
                            </div>

                            <div class="mt-3 divide-y divide-white/[0.06] border-y border-white/[0.06]">
                                @foreach($session->pending_plan['steps'] ?? [] as $step)
                                    @php
                                        $stepId = (string) ($step['id'] ?? '');
                                        $deniedPrefix = $step['denied_by_path'] ?? null;
                                    @endphp
                                    <label wire:key="plan-step-{{ $stepId }}" class="flex cursor-pointer items-start gap-3 py-2.5 text-xs">
                                        <input
                                            type="checkbox"
                                            value="{{ $stepId }}"
                                            wire:model="selectedSteps"
                                            class="mt-0.5 rounded border-white/20 bg-black text-white focus:ring-white/30"
                                            @disabled($deniedPrefix !== null || ! ($step['registered'] ?? true))
                                        >
                                        <div class="min-w-0 flex-1">
                                            <div class="flex flex-wrap items-center gap-2">
                                                @if(! empty($step['pillar']))
                                                    <span class="mono rounded border border-white/15 px-1.5 py-0.5 text-[10px] text-neutral-300">{{ $step['pillar'] }}</span>
                                                @endif
                                                <span class="mono font-medium text-white">{{ $step['tool_name'] ?? 'tool' }}</span>
                                                @if(! empty($step['title']) && $step['title'] !== ($step['tool_name'] ?? ''))
                                                    <span class="text-neutral-300">— {{ $step['title'] }}</span>
                                                @endif
                                                @if($deniedPrefix !== null)
                                                    <span class="mono rounded border border-white/15 px-1.5 py-0.5 text-[10px] text-neutral-400">Diblokir deny-path {{ $deniedPrefix }}</span>
                                                @elseif(! ($step['registered'] ?? true))
                                                    <span class="mono rounded border border-white/15 px-1.5 py-0.5 text-[10px] text-neutral-400">Tool tidak terdaftar</span>
                                                @endif
                                            </div>
                                            <p class="mt-0.5 truncate mono text-[11px] text-neutral-400">{{ $step['url'] ?? '' }}</p>
                                            @if(! empty($step['rationale']))
                                                <p class="mt-1 text-[11px] text-neutral-500">{{ $step['rationale'] }}</p>
                                            @endif
                                        </div>
                                    </label>
                                @endforeach
                            </div>

                            @error('plan')
                                <p role="alert" class="mt-2 text-xs text-neutral-200">{{ $message }}</p>
                            @enderror

                            <div class="mt-3.5 flex flex-wrap items-center gap-2">
                                <button type="button" wire:click="approvePlan" wire:loading.attr="disabled" @disabled($busy) class="btn-primary text-xs">
                                    Setujui &amp; Jalankan
                                </button>
                                <button type="button" wire:click="rejectPlan" wire:loading.attr="disabled" @disabled($busy) class="btn-secondary text-xs">
                                    Tolak Rencana
                                </button>
                            </div>
                        </div>
                    @endif

                    @if($busy)
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-mark animate-pulse" aria-hidden="true">
                                <x-jejaksa.icon name="sparkles" size="15" />
                            </span>
                            <p class="pt-0.5 text-xs text-neutral-400">Agent sedang memproses…</p>
                        </div>
                    @endif
                </div>
            </div>

            <div
                class="ai-composer-wrap"
                x-data="{
                    slashMenu: false,
                    commands: [
                        { cmd: '/plan', insert: '/plan ', desc: 'Planner OWASP WSTG (usul rencana terstruktur + Dual-Graph)' },
                        { cmd: '/graf', insert: '/graf', desc: 'Buka panel Dual-Graph (Asset & Exploration Graph)' },
                        { cmd: '/deny', insert: '/deny /logout, /delete, /transfer', desc: 'Atur daftar path terlarang untuk sesi ini' },
                        { cmd: '/scan', insert: '/scan', desc: 'Buka wizard Scan cepat (/scans/create)' },
                    ],
                    filteredCommands() {
                        const val = ($wire.prompt || '').trimStart().toLowerCase();
                        if (!this.slashMenu && !val.startsWith('/')) return [];
                        if (val.includes(' ')) return [];
                        const q = val.startsWith('/') ? val : '/';
                        return this.commands.filter(c => c.cmd.startsWith(q));
                    },
                    pickCommand(item) {
                        this.slashMenu = false;
                        if (item.cmd === '/graf') {
                            $wire.set('prompt', '');
                            $wire.toggleGraph();
                            return;
                        }
                        if (item.cmd === '/scan') {
                            window.location.href = '{{ route('scans.create') }}';
                            return;
                        }
                        $wire.set('prompt', item.insert);
                        this.$nextTick(() => document.getElementById('agent-prompt')?.focus());
                    }
                }"
                @click.outside="slashMenu = false"
            >
                <div class="relative mx-auto max-w-[720px]">
                    <div
                        x-cloak
                        x-show="filteredCommands().length > 0"
                        class="mb-2 overflow-hidden rounded-xl border border-white/[0.12] bg-[#0f0f12] shadow-2xl"
                        role="listbox"
                        aria-label="Daftar slash command"
                    >
                        <div class="border-b border-white/[0.06] px-3 py-1.5 text-[10px] font-medium uppercase tracking-[0.14em] text-neutral-500 mono">Perintah / (Slash Commands)</div>
                        <div class="divide-y divide-white/[0.05]">
                            <template x-for="item in filteredCommands()" :key="item.cmd">
                                <button
                                    type="button"
                                    @click="pickCommand(item)"
                                    class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left transition-colors hover:bg-white/[0.05]"
                                >
                                    <span class="mono text-xs font-medium text-white" x-text="item.cmd"></span>
                                    <span class="truncate text-xs text-neutral-400" x-text="item.desc"></span>
                                </button>
                            </template>
                        </div>
                    </div>
                </div>

                <form wire:submit="send" class="ai-composer">
                    @foreach(['prompt', 'targetId', 'target', 'plan'] as $field)
                        @error($field)
                            <div role="alert" class="mb-2 rounded-lg border border-white/[0.14] bg-white/[0.04] px-3 py-1.5 text-xs text-neutral-200">{{ $message }}</div>
                        @enderror
                    @endforeach

                    <label for="agent-prompt" class="sr-only">Pesan untuk agent</label>
                    <textarea
                        id="agent-prompt"
                        wire:model="prompt"
                        wire:loading.attr="disabled"
                        wire:target="send"
                        rows="2"
                        required
                        maxlength="4000"
                        class="ai-input"
                        placeholder="Ketik instruksi atau /plan, /graf, /deny…"
                        @disabled($busy)
                        @input="slashMenu = $event.target.value.trimStart().startsWith('/') && !$event.target.value.trimStart().includes(' ')"
                        @keydown.escape="slashMenu = false"
                        @keydown.ctrl.enter.prevent="$el.closest('form').requestSubmit()"
                        @keydown.meta.enter.prevent="$el.closest('form').requestSubmit()"
                    ></textarea>

                    <div x-cloak x-show="guardOpen" class="mb-2 rounded-lg border border-white/[0.07] bg-[#0a0a0c] p-2.5">
                        <label for="agent-deny-paths" class="block text-[10px] font-medium uppercase tracking-[0.12em] text-neutral-500">Daftar path terlarang (deny-path)</label>
                        <input
                            id="agent-deny-paths"
                            type="text"
                            wire:model="denyPathsInput"
                            placeholder="/logout, /delete, /transfer"
                            class="mt-1 w-full rounded border border-white/[0.08] bg-black/50 px-2.5 py-1.5 text-xs mono text-neutral-200 focus:border-white/25 focus:outline-none"
                        >
                    </div>

                    <div class="flex items-center justify-between gap-2 border-t border-white/[0.06] pt-2">
                        <div class="flex min-w-0 items-center gap-1">
                            @if($session->target)
                                <span class="truncate px-2 py-1 text-xs text-neutral-300" title="Target terikat pada sesi ini (1 sesi = 1 target)">
                                    {{ $session->target->nama }}
                                </span>
                            @elseif($targets->isNotEmpty())
                                <label for="agent-target" class="sr-only">Target</label>
                                <select id="agent-target" wire:model="targetId" class="ai-ghost-select">
                                    @foreach($targets as $target)
                                        <option value="{{ $target->id }}">{{ $target->nama }}</option>
                                    @endforeach
                                </select>
                            @else
                                <a href="{{ route('targets.index') }}" wire:navigate class="ai-ghost-btn text-xs">Tambah target dulu</a>
                            @endif

                            <span class="h-3.5 w-px bg-white/[0.08]" aria-hidden="true"></span>

                            <button type="button" @click="guardOpen = !guardOpen" class="ai-ghost-btn" :class="{ 'is-active': guardOpen }">
                                <x-jejaksa.icon name="shield" size="12" />
                                <span>Deny-path</span>
                            </button>

                            <span class="h-3.5 w-px bg-white/[0.08]" aria-hidden="true"></span>

                            <button type="button" @click="slashMenu = !slashMenu" class="ai-ghost-btn" :class="{ 'is-active': slashMenu }" title="Daftar perintah /">
                                <span class="mono text-[11px] font-semibold">/</span>
                                <span>Perintah</span>
                            </button>
                        </div>

                        <button
                            type="submit"
                            class="ai-send-btn"
                            wire:loading.attr="disabled"
                            wire:target="send"
                            @disabled($busy)
                            aria-label="Kirim"
                            title="Kirim (Ctrl+Enter)"
                        >
                            <span wire:loading.remove wire:target="send">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" /></svg>
                            </span>
                            <span wire:loading wire:target="send">
                                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle><path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4z"></path></svg>
                            </span>
                        </button>
                    </div>
                </form>
                <p class="ai-composer-note">Hanya target berizin · AI mengusulkan rencana dulu sebelum tool berjalan</p>
            </div>
        @endif
    </section>

    {{-- Dual-Graph Drawer (opened via /graf command or Graf button) --}}
    @if($session && $graphOpen)
        <aside aria-labelledby="chat-graph-heading" class="ai-drawer">
            <div class="flex items-center justify-between border-b border-white/[0.06] px-4 py-3">
                <div>
                    <h2 id="chat-graph-heading" class="text-[11px] font-medium uppercase tracking-[0.14em] text-neutral-200">Dual-Graph</h2>
                    <p class="mt-0.5 mono text-[10px] text-neutral-500">Asset {{ $dualGraph['counts']['asset'] }} · Exploration {{ $dualGraph['counts']['exploration'] }} · Edge {{ $dualGraph['counts']['edges'] }}</p>
                </div>
                <button type="button" wire:click="toggleGraph" class="icon-btn !h-7 !w-7" aria-label="Tutup panel graf">
                    <x-jejaksa.icon name="close" size="14" />
                </button>
            </div>

            <div class="flex items-center gap-1 border-b border-white/[0.06] px-3.5 py-2">
                <button type="button" wire:click="setGraphFilter('all')" class="ai-ghost-btn !py-1 text-[11px] {{ $graphFilter === 'all' ? 'is-active' : '' }}">Semua</button>
                <button type="button" wire:click="setGraphFilter('asset')" class="ai-ghost-btn !py-1 text-[11px] {{ $graphFilter === 'asset' ? 'is-active' : '' }}">Asset ({{ $dualGraph['counts']['asset'] }})</button>
                <button type="button" wire:click="setGraphFilter('exploration')" class="ai-ghost-btn !py-1 text-[11px] {{ $graphFilter === 'exploration' ? 'is-active' : '' }}">Exploration ({{ $dualGraph['counts']['exploration'] }})</button>
            </div>

            <div class="flex-1 space-y-2.5 overflow-y-auto p-3.5">
                @forelse($graphNodes as $node)
                    <div wire:key="graph-node-{{ $node['key'] }}" class="rounded-xl border border-white/[0.08] bg-[#0a0a0c] p-3">
                        <div class="flex flex-wrap items-center justify-between gap-1.5">
                            <span class="mono rounded border border-white/[0.1] px-1.5 py-0.5 text-[10px] uppercase text-neutral-300">{{ $node['graph'] }} · {{ $node['kind'] }}</span>
                            @if($node['severity'])
                                <x-jejaksa.badge :value="$node['severity']" />
                            @else
                                <span class="mono text-[10px] text-neutral-500">{{ $node['status'] }}</span>
                            @endif
                        </div>
                        <p class="mt-2 break-all text-xs font-medium text-neutral-100">{{ $node['label'] }}</p>
                        @if(! empty($node['meta']['cwe']) || ! empty($node['meta']['pillar']) || ! empty($node['meta']['tool']))
                            <p class="mt-1 mono text-[10px] text-neutral-500">
                                {{ collect([$node['meta']['pillar'] ?? null, $node['meta']['tool'] ?? null, $node['meta']['cwe'] ?? null, $node['meta']['owasp'] ?? null])->filter()->implode(' · ') }}
                            </p>
                        @endif
                    </div>
                @empty
                    <p class="px-1 py-8 text-center text-xs text-neutral-500">Ketik <span class="mono text-neutral-300">/plan</span> atau setujui scan untuk membangun Asset &amp; Exploration Graph sesi ini.</p>
                @endforelse

                @if($dualGraph['edges'] !== [])
                    <div class="border-t border-white/[0.06] pt-3">
                        <p class="mb-2 mono text-[10px] uppercase tracking-[0.12em] text-neutral-500">Relasi ({{ count($dualGraph['edges']) }})</p>
                        <div class="space-y-1">
                            @foreach(array_slice($dualGraph['edges'], 0, 15) as $edge)
                                <p class="truncate mono text-[10px] text-neutral-500">{{ $edge['relation'] }} → {{ \Illuminate\Support\Str::afterLast($edge['to'], ':') }}</p>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        </aside>
    @endif

    {{-- Hidden-by-default Code Drawer (opens on click) --}}
    <aside x-cloak x-show="codeOpen" aria-labelledby="chat-code-heading" class="ai-drawer">
        <div class="flex items-center justify-between border-b border-white/[0.06] px-4 py-3">
            <h2 id="chat-code-heading" class="text-[11px] font-medium uppercase tracking-[0.14em] text-neutral-300">Kode dari Anda</h2>
            <button type="button" @click="codeOpen = false" class="icon-btn !h-7 !w-7" aria-label="Tutup panel kode">
                <x-jejaksa.icon name="close" size="14" />
            </button>
        </div>
        <div class="flex-1 space-y-3 overflow-y-auto p-3.5">
            @forelse($codeBlocks as $block)
                <figure class="min-w-0 overflow-hidden rounded-xl border border-white/[0.07] bg-[#050506]">
                    <figcaption class="break-words border-b border-white/[0.06] px-3 py-2 text-[11px] mono text-neutral-400">{{ $block['language'] }}</figcaption>
                    <pre tabindex="0" class="max-h-80 overflow-auto p-3 text-xs text-neutral-200"><code>{{ $block['code'] }}</code></pre>
                </figure>
            @empty
                <p class="px-1 py-8 text-center text-xs text-neutral-500">Kirim blok kode Markdown dengan tiga backtick untuk menampilkannya di sini.</p>
            @endforelse
        </div>
    </aside>
</div>
