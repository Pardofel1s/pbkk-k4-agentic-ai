@php($highCount = $openFindings->whereIn('severity', ['high', 'critical'])->count())
<div class="page-head">
    <div>
        <h1 class="page-title">Ringkasan</h1>
        <p class="page-description">Halo, {{ auth()->user()->name }}. Pantau target, pemindaian, dan temuan Anda di sini.</p>
    </div>
    @can('scans.run')
        <a href="{{ route('scans.create') }}" class="btn-primary" wire:navigate><x-jejaksa.icon name="plus" size="16" />Pemindaian baru</a>
    @elsecan('targets.create')
        <a href="{{ route('targets.create') }}" class="btn-primary" wire:navigate><x-jejaksa.icon name="plus" size="16" />Tambah target</a>
    @endcan
</div>

@if(! $hasAiReady)
    <div class="mb-6 flex flex-wrap items-center justify-between gap-4 rounded-xl border border-amber-400/30 bg-amber-950/20 px-5 py-4">
        <div class="min-w-0">
            <p class="text-sm font-medium text-amber-100">Konfigurasi AI belum aktif</p>
            <p class="mt-0.5 text-xs text-amber-200/75">Masukkan API key atau aktifkan Ollama lokal agar Chat AI dan Analisis Laporan bisa digunakan.</p>
        </div>
        <a href="{{ route('settings') }}" class="btn-secondary shrink-0" wire:navigate>Atur AI<x-jejaksa.icon name="arrow" size="15" /></a>
    </div>
@endif

<div class="mb-7 grid grid-cols-2 gap-4 xl:grid-cols-4">
    @foreach([
        ['Target terdaftar', $targetCount, 'target', 'Aktif di workspace'],
        ['Pemindaian aktif', $activeScans, 'scan', 'Sedang berjalan'],
        ['Temuan terbuka', $openFindings->count(), 'shield', $highCount.' prioritas tinggi'],
        ['Laporan', $reportCount, 'file', 'Arsip dokumen'],
    ] as [$label, $value, $icon, $caption])
        <article class="stat">
            <div class="stat-label">{{ $label }}<x-jejaksa.icon :name="$icon" size="16" /></div>
            <p class="stat-value {{ $icon === 'shield' && $value > 0 ? 'text-amber-200' : '' }}">{{ str_pad((string) $value, 2, '0', STR_PAD_LEFT) }}</p>
            <p class="mt-3 text-[11px] muted">{{ $caption }}</p>
        </article>
    @endforeach
</div>

<div class="mb-7 grid gap-5 xl:grid-cols-[1.65fr_1fr]">
    <section class="panel">
        <div class="panel-heading">
            <h2 class="text-sm font-semibold">Prioritas peninjauan</h2>
            <a class="text-link" href="{{ route('findings.index') }}" wire:navigate>Lihat semua ↗</a>
        </div>
        <div class="p-5">
            <div class="mb-5 flex items-center gap-5">
                <span class="flex h-16 w-16 shrink-0 items-center justify-center rounded-full border-4 {{ $openFindings->count() > 0 ? 'border-amber-300/70' : 'border-white/10' }} text-xl font-semibold">{{ $openFindings->count() }}</span>
                <div>
                    <p class="text-sm font-medium">Temuan menunggu tindak lanjut</p>
                    <div class="mt-2 flex flex-wrap gap-4 text-[11px] muted">
                        <span><span class="text-red-300">●</span> {{ $highCount }} Tinggi</span>
                        <span><span class="text-amber-200">●</span> {{ $openFindings->where('severity', 'medium')->count() }} Sedang</span>
                        <span><span class="text-sky-300">●</span> {{ $openFindings->where('severity', 'low')->count() }} Rendah</span>
                    </div>
                </div>
            </div>
            @forelse($openFindings->sortBy(fn ($finding) => array_search($finding->severity, ['critical', 'high', 'medium', 'low', 'info']))->take(3) as $finding)
                <a href="{{ route('findings.show', $finding) }}" class="flex items-center justify-between gap-4 border-t border-white/[0.06] py-3 transition-colors hover:text-white" wire:navigate>
                    <div class="min-w-0">
                        <p class="truncate text-xs font-medium">{{ $finding->vulnerabilityType->nama }}</p>
                        <p class="mt-0.5 text-[11px] muted">{{ $finding->scan->target->nama }} · #{{ $finding->id }}</p>
                    </div>
                    <x-jejaksa.badge :value="$finding->severity" />
                </a>
            @empty
                <p class="border-t border-white/[0.06] pt-4 text-xs muted">Belum ada temuan terbuka.</p>
            @endforelse
        </div>
    </section>

    <section class="panel">
        <div class="panel-heading">
            <h2 class="text-sm font-semibold">Aksi cepat</h2>
        </div>
        <div class="divide-y divide-white/[0.06]">
            @foreach(array_filter([
                ['targets.create', 'target', 'Tambah target baru', auth()->user()->can('targets.create')],
                ['scans.create', 'scan', 'Mulai pemindaian', auth()->user()->can('scans.run')],
                ['agent.chat', 'sparkles', 'Buka Chat AI', auth()->user()->can('chat.use')],
                ['settings', 'settings', 'Pengaturan AI & tool', true],
            ], fn ($step) => $step[3]) as [$route, $icon, $label])
                <a href="{{ route($route) }}" class="flex items-center gap-3 px-5 py-3.5 text-sm text-zinc-200 transition-colors hover:bg-white/[0.025] hover:text-white" wire:navigate>
                    <x-jejaksa.icon :name="$icon" size="16" class="text-zinc-400" />
                    <span class="flex-1">{{ $label }}</span>
                    <x-jejaksa.icon name="chevron" size="14" class="muted" />
                </a>
            @endforeach
        </div>
    </section>
</div>

<section class="panel min-w-0">
    <div class="panel-heading">
        <h2 class="text-sm font-semibold">Pemindaian terakhir</h2>
        <a href="{{ route('scans.index') }}" class="text-link" wire:navigate>Semua pemindaian ↗</a>
    </div>
    @include('jejaksa.partials.scan-table', ['scans' => $recentScans])
</section>
