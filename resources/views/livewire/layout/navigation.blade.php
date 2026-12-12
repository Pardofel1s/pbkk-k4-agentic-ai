<?php

use App\Livewire\Actions\Logout;
use App\Models\ArtexMission;
use App\Models\ChatSession;
use App\Models\Target;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new class extends Component
{
    public ?int $activeSessionId = null;

    public ?int $activeMissionId = null;

    public function mount(): void
    {
        $user = auth()->user();

        if ($user->can('chat.use')) {
            $this->activeSessionId = (int) ($user->chatSessions()->latest('id')->value('id') ?: 0) ?: null;
        }

        if ($user->can('viewAny', ArtexMission::class)) {
            $this->activeMissionId = (int) (ArtexMission::query()->visibleTo($user)->latest('id')->value('id') ?: 0) ?: null;
        }
    }

    #[On('agent-session-selected')]
    public function syncActiveSession(int $sessionId): void
    {
        $this->activeSessionId = $sessionId;
    }

    #[On('agent-session-created')]
    public function handleSessionCreated(int $sessionId): void
    {
        $this->activeSessionId = $sessionId;
    }

    #[On('artex-mission-selected')]
    public function syncActiveMission(int $missionId): void
    {
        $this->activeMissionId = $missionId;
    }

    #[On('artex-mission-created')]
    public function handleMissionCreated(int $missionId): void
    {
        $this->activeMissionId = $missionId;
    }

    #[On('artex-mission-new')]
    public function clearActiveMission(): void
    {
        $this->activeMissionId = null;
    }

    public function logout(Logout $logout): void
    {
        $logout();
        $this->redirect('/', navigate: true);
    }

    public function with(): array
    {
        $user = auth()->user();
        $isArtex = request()->routeIs('artex.console');
        $isAgent = request()->routeIs('agent.chat');

        $chatRoute = $user->can('create', ChatSession::class) ? 'agent.chat' : 'artex.console';

        $coreItems = array_values(array_filter([
            [
                'route' => $chatRoute,
                'icon' => 'sparkles',
                'label' => 'Chat AI',
                'visible' => $user->can('create', ChatSession::class) || $user->can('viewAny', ArtexMission::class),
                'active' => $isAgent || $isArtex,
            ],
            [
                'route' => 'targets.index',
                'icon' => 'target',
                'label' => 'Target',
                'visible' => $user->can('viewAny', Target::class),
                'active' => request()->routeIs('targets.*'),
            ],
            [
                'route' => 'scans.index',
                'icon' => 'scan',
                'label' => 'Pemindaian',
                'visible' => true,
                'active' => request()->routeIs('scans.*', 'executions.*'),
            ],
            [
                'route' => 'findings.index',
                'icon' => 'shield',
                'label' => 'Temuan',
                'visible' => true,
                'active' => request()->routeIs('findings.*'),
            ],
        ], fn (array $item): bool => $item['visible']));

        $moreItems = array_values(array_filter([
            ['route' => 'dashboard', 'icon' => 'grid', 'label' => 'Ringkasan', 'visible' => true, 'active' => request()->routeIs('dashboard')],
            ['route' => 'artex.console', 'icon' => 'graph', 'label' => 'ARTEX Orchestrator', 'visible' => $user->can('viewAny', ArtexMission::class), 'active' => $isArtex],
            ['route' => 'reports.index', 'icon' => 'file', 'label' => 'Laporan', 'visible' => true, 'active' => request()->routeIs('reports.*')],
            ['route' => 'certificates.index', 'icon' => 'award', 'label' => 'Sertifikat', 'visible' => true, 'active' => request()->routeIs('certificates.*')],
            ['route' => 'scan-profiles.index', 'icon' => 'settings', 'label' => 'Profil scan', 'visible' => $user->can('targets.view-any'), 'active' => request()->routeIs('scan-profiles.*')],
            ['route' => 'tools.index', 'icon' => 'tool', 'label' => 'Katalog tool', 'visible' => $user->can('targets.view-any'), 'active' => request()->routeIs('tools.*')],
            ['route' => 'vulnerability-types.index', 'icon' => 'code', 'label' => 'Jenis kerentanan', 'visible' => true, 'active' => request()->routeIs('vulnerability-types.*')],
            ['route' => 'users.index', 'icon' => 'users', 'label' => 'Pengguna & akses', 'visible' => true, 'active' => request()->routeIs('users.*')],
        ], fn (array $item): bool => $item['visible']));

        $chatHistory = $user->can('chat.use')
            ? $user->chatSessions()->latest('id')->take(15)->get()
            : collect();

        $missionHistory = $user->can('viewAny', ArtexMission::class)
            ? ArtexMission::query()->visibleTo($user)->with('target')->latest('id')->take(15)->get()
            : collect();

        return [
            'user' => $user,
            'isArtex' => $isArtex,
            'isAgent' => $isAgent,
            'moreDefaultOpen' => request()->routeIs('dashboard', 'reports.*', 'certificates.*', 'scan-profiles.*', 'tools.*', 'vulnerability-types.*', 'users.*', 'settings', 'profile'),
            'coreItems' => $coreItems,
            'moreItems' => $moreItems,
            'chatHistory' => $chatHistory,
            'missionHistory' => $missionHistory,
            'canCreateArtex' => $user->can('create', ArtexMission::class),
            'canViewArtex' => $user->can('viewAny', ArtexMission::class),
            'canCreateChat' => $user->can('create', ChatSession::class),
            'canUseChat' => $user->can('chat.use'),
        ];
    }
}; ?>

<div>
    <div x-cloak x-show="navigationOpen" class="fixed inset-0 z-30 bg-black/70 md:hidden" @click="navigationOpen = false; $nextTick(() => document.getElementById('open-workspace-navigation')?.focus())" aria-hidden="true"></div>
    <aside
        id="workspace-navigation"
        class="sidebar sidebar--unified"
        :inert="isMobile && !navigationOpen"
        :class="{ 'is-open': navigationOpen }"
        x-data="{ moreOpen: {{ $moreDefaultOpen ? 'true' : 'false' }} }"
        @keydown.tab="if (isMobile && navigationOpen) { const items = [...$el.querySelectorAll('a,button')].filter(el => el.offsetParent !== null); if ($event.shiftKey && document.activeElement === items[0]) { $event.preventDefault(); items.at(-1).focus(); } else if (!$event.shiftKey && document.activeElement === items.at(-1)) { $event.preventDefault(); items[0].focus(); } }"
    >
        {{-- Brand --}}
        <div class="flex items-center justify-between gap-2 px-1.5 pb-4 pt-0.5">
            <a href="{{ route('home') }}" aria-label="Jejaksa beranda" wire:navigate class="inline-flex items-center">
                <img class="h-6 w-auto" src="{{ asset('brand/jejaksa-logo-dark.svg') }}" alt="jejaksa" width="100" height="35">
            </a>
            <button id="close-workspace-navigation" type="button" class="icon-btn !h-7 !w-7 md:hidden" @click="navigationOpen = false; $nextTick(() => document.getElementById('open-workspace-navigation')?.focus())" aria-label="Tutup navigasi">
                <x-jejaksa.icon name="close" size="15" />
            </button>
        </div>

        {{-- Primary New Action --}}
        @if($isArtex && $canCreateArtex)
            <button
                type="button"
                @click="$dispatch('artex-mission-new'); navigationOpen = false"
                class="mb-3 flex w-full items-center justify-between rounded-lg border border-white/[0.07] bg-white/[0.035] px-2.5 py-2 text-[12.5px] font-medium text-neutral-100 transition-colors hover:border-white/[0.14] hover:bg-white/[0.07]"
            >
                <span class="inline-flex items-center gap-2">
                    <x-jejaksa.icon name="plus" size="14" class="text-white" />
                    <span>Misi ARTEX baru</span>
                </span>
            </button>
        @elseif($isAgent && $canCreateChat)
            <button
                type="button"
                @click="$dispatch('agent-session-new'); navigationOpen = false"
                class="mb-3 flex w-full items-center justify-between rounded-lg border border-white/[0.07] bg-white/[0.035] px-2.5 py-2 text-[12.5px] font-medium text-neutral-100 transition-colors hover:border-white/[0.14] hover:bg-white/[0.07]"
            >
                <span class="inline-flex items-center gap-2">
                    <x-jejaksa.icon name="plus" size="14" class="text-white" />
                    <span>Obrolan baru</span>
                </span>
            </button>
        @elseif($canCreateChat)
            <a
                href="{{ route('agent.chat') }}"
                wire:navigate
                class="mb-3 flex w-full items-center justify-between rounded-lg border border-white/[0.07] bg-white/[0.035] px-2.5 py-2 text-[12.5px] font-medium text-neutral-100 transition-colors hover:border-white/[0.14] hover:bg-white/[0.07]"
            >
                <span class="inline-flex items-center gap-2">
                    <x-jejaksa.icon name="plus" size="14" class="text-white" />
                    <span>Obrolan baru</span>
                </span>
            </a>
        @endif

        {{-- 4 Core Navigation Items + Collapsible Lainnya --}}
        <nav aria-label="Navigasi workspace" class="space-y-0.5">
            @foreach($coreItems as $item)
                <a href="{{ route($item['route']) }}" wire:navigate class="nav-item !py-2 {{ $item['active'] ? 'active' : '' }}" @if($item['active']) aria-current="page" @endif>
                    <x-jejaksa.icon :name="$item['icon']" size="15" />
                    <span>{{ $item['label'] }}</span>
                </a>
            @endforeach

            <button
                type="button"
                @click="moreOpen = !moreOpen"
                class="nav-item w-full justify-between !py-2 text-neutral-500"
                :aria-expanded="moreOpen"
            >
                <span class="inline-flex items-center gap-2.5">
                    <x-jejaksa.icon name="grid" size="14" />
                    <span>Lainnya</span>
                </span>
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" class="transition-transform duration-150" :class="{ 'rotate-90': moreOpen }" aria-hidden="true"><path d="M9 6l6 6-6 6" /></svg>
            </button>

            <div x-cloak x-show="moreOpen" class="space-y-0.5 pl-3 pt-0.5">
                @foreach($moreItems as $item)
                    <a href="{{ route($item['route']) }}" wire:navigate class="nav-item !py-1.5 text-xs {{ $item['active'] ? 'active' : '' }}" @if($item['active']) aria-current="page" @endif>
                        <x-jejaksa.icon :name="$item['icon']" size="13" />
                        <span>{{ $item['label'] }}</span>
                    </a>
                @endforeach
            </div>
        </nav>

        {{-- Unified History Rail right inside the same sidebar --}}
        @if($isArtex && $canViewArtex)
            <div class="mt-4 flex min-h-0 flex-1 flex-col border-t border-white/[0.06] pt-3.5">
                <p class="mb-2 px-2.5 text-[10px] font-medium uppercase tracking-[0.14em] text-neutral-500">Riwayat Misi</p>
                <div class="flex-1 space-y-0.5 overflow-y-auto pr-0.5">
                    @forelse($missionHistory as $item)
                        @php
                            $dot = match ($item->status) {
                                \App\Models\ArtexMission::COMPLETED => 'bg-white',
                                \App\Models\ArtexMission::RUNNING, \App\Models\ArtexMission::PLANNING => 'bg-neutral-200 animate-pulse',
                                \App\Models\ArtexMission::AWAITING_APPROVAL, \App\Models\ArtexMission::QUEUED => 'bg-neutral-400',
                                default => 'bg-neutral-600',
                            };
                        @endphp
                        <button
                            type="button"
                            wire:key="nav-artex-{{ $item->id }}"
                            @click="$dispatch('artex-mission-selected', { missionId: {{ $item->id }} }); navigationOpen = false"
                            class="ai-rail-item {{ $activeMissionId === $item->id ? 'is-active' : '' }}"
                        >
                            <div class="flex items-center gap-2">
                                <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $dot }}"></span>
                                <span class="truncate text-[12.5px] {{ $activeMissionId === $item->id ? 'font-medium text-white' : 'text-neutral-300' }}">{{ \Illuminate\Support\Str::limit($item->objective, 34) }}</span>
                            </div>
                            <p class="mt-0.5 truncate pl-3.5 text-[10px] text-neutral-500 mono">{{ $item->target?->nama ?? 'Target' }} · #{{ $item->id }}</p>
                        </button>
                    @empty
                        <p class="px-2.5 py-3 text-xs text-neutral-600">Belum ada misi.</p>
                    @endforelse
                </div>
            </div>
        @elseif($canUseChat)
            <div class="mt-4 flex min-h-0 flex-1 flex-col border-t border-white/[0.06] pt-3.5">
                <p class="mb-2 px-2.5 text-[10px] font-medium uppercase tracking-[0.14em] text-neutral-500">Riwayat Chat</p>
                <div class="flex-1 space-y-0.5 overflow-y-auto pr-0.5">
                    @forelse($chatHistory as $item)
                        @if($isAgent)
                            <button
                                type="button"
                                wire:key="nav-chat-{{ $item->id }}"
                                @click="$dispatch('agent-session-selected', { sessionId: {{ $item->id }} }); navigationOpen = false"
                                class="ai-rail-item {{ $activeSessionId === $item->id ? 'is-active' : '' }}"
                            >
                                <p class="truncate text-[12.5px] {{ $activeSessionId === $item->id ? 'font-medium text-white' : 'text-neutral-300' }}">{{ $item->judul ?? 'Sesi #'.$item->id }}</p>
                                <p class="mt-0.5 text-[10px] text-neutral-500 mono">{{ $item->model_llm ?? config('llm.model') }}</p>
                            </button>
                        @else
                            <a
                                href="{{ route('agent.chat') }}"
                                wire:navigate
                                wire:key="nav-chat-link-{{ $item->id }}"
                                class="ai-rail-item"
                            >
                                <p class="truncate text-[12.5px] text-neutral-300">{{ $item->judul ?? 'Sesi #'.$item->id }}</p>
                                <p class="mt-0.5 text-[10px] text-neutral-500 mono">{{ $item->created_at?->diffForHumans(short: true) }}</p>
                            </a>
                        @endif
                    @empty
                        <p class="px-2.5 py-3 text-xs text-neutral-600">Belum ada sesi.</p>
                    @endforelse
                </div>
            </div>
        @else
            <div class="flex-1"></div>
        @endif

        {{-- Compact Bottom User & Actions Row (Account avatar keeps its color) --}}
        <div class="mt-3 flex items-center justify-between gap-2 border-t border-white/[0.06] pt-3">
            <a href="{{ route('profile') }}" wire:navigate class="flex min-w-0 items-center gap-2.5 rounded-lg px-1.5 py-1 transition-colors hover:bg-white/[0.04]">
                <span class="avatar !h-7 !w-7 !text-[11px]">{{ mb_strtoupper(mb_substr($user->name, 0, 2)) }}</span>
                <div class="min-w-0">
                    <p class="truncate text-xs font-medium text-neutral-100" x-data="{{ json_encode(['name' => $user->name]) }}" x-text="name" @profile-updated.window="name = $event.detail.name"></p>
                    <p class="truncate text-[10px] capitalize text-neutral-500">{{ $user->getRoleNames()->implode(', ') }}</p>
                </div>
            </a>
            <div class="flex shrink-0 items-center gap-0.5">
                <a href="{{ route('settings') }}" wire:navigate class="icon-btn !h-7 !w-7" aria-label="Pengaturan" title="Pengaturan">
                    <x-jejaksa.icon name="settings" size="14" />
                </a>
                <button type="button" wire:click="logout" class="icon-btn !h-7 !w-7" aria-label="Keluar" title="Keluar">
                    <x-jejaksa.icon name="logout" size="14" />
                </button>
            </div>
        </div>
    </aside>
</div>
