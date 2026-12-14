<div class="page-head">
    <div>
        <h1 class="page-title">Katalog tool</h1>
        <p class="page-description">
            Tool DAST yang bisa dijalankan scan dan agent AI.
            @if($canManageTools)
                Nyalakan atau matikan sesuai kebutuhan perangkat Anda.
            @endif
        </p>
    </div>
</div>
<div class="info-box mb-6">Tool nonaktif ditolak oleh scan dan agent AI. Semua tool hanya mengirim request ke host di dalam scope target.</div>
<div class="grid gap-5 lg:grid-cols-3">
    @foreach($tools as $tool)
        <article class="panel flex flex-col p-6">
            <div class="mb-6 flex items-center justify-between gap-3">
                <span class="feature-icon mb-0"><x-jejaksa.icon name="tool" /></span>
                @if($canManageTools)
                    <button
                        type="button"
                        role="switch"
                        aria-checked="{{ $tool->status ? 'true' : 'false' }}"
                        aria-label="Ubah status {{ $tool->nama }}"
                        wire:click="toggleTool({{ $tool->id }})"
                        wire:loading.attr="disabled"
                        class="toggle-switch"
                    >
                        <span class="toggle-switch-thumb"></span>
                    </button>
                @endif
            </div>
            <h2 class="text-base font-semibold mono {{ $tool->status ? 'text-zinc-100' : 'text-zinc-500' }}">{{ $tool->nama }}</h2>
            <p class="mt-2 min-h-12 text-xs leading-6 muted">{{ $tool->deskripsi }}</p>
            <dl class="mt-6 space-y-3 border-t border-white/[0.06] pt-4 text-xs">
                <div class="flex items-center justify-between">
                    <dt class="muted">Status</dt>
                    <dd class="inline-flex items-center gap-2 {{ $tool->status ? 'text-zinc-200' : 'text-zinc-500' }}">
                        <span class="status-dot {{ $tool->status ? 'bg-teal-400' : 'bg-zinc-600' }}"></span>
                        {{ $tool->status ? 'Aktif' : 'Nonaktif' }}
                    </dd>
                </div>
                <div class="flex items-center justify-between"><dt class="muted">Dijalankan</dt><dd>{{ $tool->tool_calls_count }} kali</dd></div>
            </dl>
        </article>
    @endforeach
</div>
