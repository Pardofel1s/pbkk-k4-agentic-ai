<a href="{{ route('scans.index') }}" wire:navigate class="text-link">← Semua pemindaian</a>
<div class="page-head mt-4">
    <div>
        <h1 class="page-title">Pemindaian baru</h1>
        <p class="page-description">Pilih target, tentukan profil tool, lalu mulai pemindaian.</p>
    </div>
</div>
<form wire:submit="startScan" class="max-w-3xl space-y-6">
    <section class="panel p-6">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-base font-semibold">1. Pilih target</h2>
            <a href="{{ route('targets.create') }}" class="text-link" wire:navigate>+ Tambah target</a>
        </div>
        <div class="mt-4 grid gap-3 sm:grid-cols-2">
            @forelse($targets as $target)
                <label class="flex cursor-pointer items-start gap-3 rounded-lg border p-4 transition-colors {{ $targetId === $target->id ? 'border-teal-400/70 bg-teal-950/25' : 'border-white/[0.08] hover:border-white/[0.18]' }}">
                    <input type="radio" wire:model.live="targetId" value="{{ $target->id }}" name="target" class="mt-0.5">
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-medium text-zinc-100">{{ $target->nama }}</span>
                        <span class="mt-0.5 block truncate mono text-[11px] font-normal muted">{{ $target->base_url }}</span>
                    </span>
                </label>
            @empty
                <p class="text-sm muted sm:col-span-2">Belum ada target. <a class="text-link" href="{{ route('targets.create') }}" wire:navigate>Tambahkan target dulu</a>.</p>
            @endforelse
        </div>

        @if($selectedTarget)
            <div class="mt-4 grid gap-4 rounded-lg border border-white/[0.06] bg-white/[0.02] p-4 sm:grid-cols-2">
                <div>
                    <p class="text-[11px] uppercase tracking-wider muted">Dalam scope</p>
                    <pre class="mt-1.5 text-teal-200">{{ parse_url($selectedTarget->base_url, PHP_URL_HOST) }}@if($selectedTarget->targetScopeRules->where('tipe', 'include')->isNotEmpty())
{{ $selectedTarget->targetScopeRules->where('tipe', 'include')->pluck('pola_domain')->implode("\n") }}@endif</pre>
                </div>
                <div>
                    <p class="text-[11px] uppercase tracking-wider muted">Dikecualikan</p>
                    <pre class="mt-1.5 text-amber-200">{{ $selectedTarget->targetScopeRules->where('tipe', 'exclude')->pluck('pola_domain')->implode("\n") ?: 'Tidak ada' }}</pre>
                </div>
                @if($selectedTarget->targetTestAccounts->isNotEmpty())
                    <div class="field sm:col-span-2 border-t border-white/[0.06] pt-3">
                        <label for="scan-account">Akun uji (opsional)</label>
                        <select id="scan-account" wire:model="accountId">
                            <option value="">Tanpa akun · pengujian publik</option>
                            @foreach($selectedTarget->targetTestAccounts as $account)
                                <option value="{{ $account->id }}">{{ $account->username }} · {{ $account->label_role }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>
        @endif
    </section>

    <section class="panel p-6">
        <div class="flex items-center justify-between gap-3">
            <h2 class="text-base font-semibold">2. Pilih profil tool</h2>
            <a href="{{ route('scan-profiles.index') }}" class="text-link" wire:navigate>Kelola profil</a>
        </div>
        <div class="mt-4 space-y-3">
            @forelse($profiles as $profile)
                <label class="flex cursor-pointer items-start gap-3.5 rounded-lg border p-4 transition-colors {{ $profileId === $profile->id ? 'border-teal-400/70 bg-teal-950/25' : 'border-white/[0.08] hover:border-white/[0.18]' }}">
                    <input type="radio" wire:model.live="profileId" value="{{ $profile->id }}" name="profile" class="mt-0.5">
                    <span class="min-w-0 flex-1">
                        <span class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-sm font-medium text-zinc-100">{{ $profile->nama }}</span>
                            <span class="text-[11px] uppercase muted">{{ $profile->tipe }}</span>
                        </span>
                        @if($profile->deskripsi)
                            <span class="mt-1 block text-xs font-normal muted">{{ $profile->deskripsi }}</span>
                        @endif
                        <span class="mt-2.5 flex flex-wrap gap-1.5">
                            @foreach($profile->pengaturan['tools'] ?? [] as $tool)
                                <span class="badge badge-neutral mono">{{ $tool }}</span>
                            @endforeach
                        </span>
                    </span>
                </label>
            @empty
                <p class="text-sm muted">Belum ada profil scan. <a class="text-link" href="{{ route('scan-profiles.index') }}" wire:navigate>Buat profil</a>.</p>
            @endforelse
        </div>
    </section>

    <section class="panel p-6">
        <label class="flex cursor-pointer items-start gap-3">
            <input type="checkbox" wire:model="acknowledged" class="mt-0.5 rounded">
            <span class="text-xs leading-6 text-zinc-200">Saya sudah memeriksa scope target dan memahami bahwa tool akan mengirim request pengujian ke alamat tersebut.</span>
        </label>
        <div class="mt-5 flex items-center justify-between gap-3 border-t border-white/[0.07] pt-5">
            <a href="{{ route('scans.index') }}" wire:navigate class="btn-ghost">Batal</a>
            <button type="submit" class="btn-primary" wire:loading.attr="disabled">
                <x-jejaksa.icon name="play" size="15" />
                Mulai scan
            </button>
        </div>
    </section>
</form>
