<div class="page-head">
    <div>
        <h1 class="page-title">Katalog tool</h1>
        <p class="page-description">Tool DAST yang bisa dijalankan scan dan agent AI.</p>
    </div>
</div>
<div class="info-box mb-6">Tool nonaktif ditolak oleh scan dan agent AI. Semua tool hanya mengirim request ke host di dalam scope target.</div>
@can('users.manage')
    <section class="panel mb-6 p-6" aria-labelledby="allowed-hosts-heading">
        <h2 id="allowed-hosts-heading" class="font-semibold">Whitelist host</h2>
        <form wire:submit="addAllowedHost" class="mt-4 flex flex-wrap items-end gap-3">
            <div class="field min-w-0 grow">
                <label for="new-allowed-host">Nama host atau alamat IP</label>
                <input id="new-allowed-host" type="text" wire:model="newAllowedHost" placeholder="app.example.test" required>
            </div>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">Tambah host</button>
        </form>
        <ul class="mt-4 divide-y divide-slate-700">
            @forelse($allowedHosts as $allowedHost)
                <li wire:key="allowed-host-{{ $allowedHost->id }}" class="flex flex-wrap items-center gap-3 py-3">
                    <span class="mono grow break-all text-sm">{{ $allowedHost->host }}</span>
                    <x-jejaksa.badge :value="$allowedHost->is_active ? 'active' : 'inactive'" />
                    <button type="button" class="btn-secondary text-xs" wire:loading.attr="disabled" wire:click="setAllowedHostStatus({{ $allowedHost->id }}, {{ $allowedHost->is_active ? 'false' : 'true' }})">
                        {{ $allowedHost->is_active ? 'Nonaktifkan' : 'Aktifkan' }}
                    </button>
                </li>
            @empty
                <li class="py-3 text-sm muted">Belum ada host terdaftar.</li>
            @endforelse
        </ul>
    </section>
@endcan
<div class="grid gap-5 lg:grid-cols-3">
    @foreach($tools as $tool)
        <article class="panel flex flex-col p-6">
            <span class="feature-icon"><x-jejaksa.icon name="tool" /></span>
            <h2 class="text-lg font-semibold mono">{{ $tool->nama }}</h2>
            <p class="mt-2 min-h-12 text-sm muted">{{ $tool->deskripsi }}</p>
            <dl class="mt-6 space-y-4 text-xs">
                <div class="flex items-center justify-between"><dt class="muted">Status</dt><dd><x-jejaksa.badge :value="$tool->status ? 'active' : 'inactive'" /></dd></div>
                <div class="flex items-center justify-between"><dt class="muted">Dijalankan</dt><dd>{{ $tool->tool_calls_count }} kali</dd></div>
            </dl>
            @can('users.manage')
                <button wire:loading.attr="disabled" type="button" class="btn-secondary mt-auto w-full text-xs" wire:click="toggleTool({{ $tool->id }})">{{ $tool->status ? 'Nonaktifkan' : 'Aktifkan' }}</button>
            @endcan
        </article>
    @endforeach
</div>
