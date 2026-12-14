<div class="page-head">
    <div>
        <h1 class="page-title">Profil scan</h1>
        <p class="page-description">Paket kombinasi tool untuk mempercepat pengujian berulang.</p>
    </div>
    @can('profiles.create')
        <button wire:loading.attr="disabled" type="button" class="btn-primary" wire:click="$toggle('showProfileForm')"><x-jejaksa.icon name="plus" size="16" />Profil baru</button>
    @endcan
</div>
@if($showProfileForm)
    <form wire:submit="saveProfile" class="panel mb-6 p-6">
        <h2 class="mb-5 text-base font-semibold">Profil baru</h2>
        <div class="grid gap-4 md:grid-cols-3">
            <div class="field"><label for="profile-name">Nama profil</label><input id="profile-name" wire:model="profileForm.nama" required maxlength="100" placeholder="Contoh: Audit Header & TLS"></div>
            <div class="field">
                <label for="profile-type">Tipe</label>
                <select id="profile-type" wire:model="profileForm.tipe">
                    <option value="quick">Quick</option>
                    <option value="full">Full</option>
                    <option value="auth">Auth</option>
                </select>
            </div>
            <div class="field"><label for="profile-description">Deskripsi</label><input id="profile-description" wire:model="profileForm.deskripsi" maxlength="300" placeholder="Keterangan singkat profil"></div>
        </div>
        <fieldset class="mt-5">
            <legend class="mb-3 text-xs font-medium text-zinc-300">Pilih tool yang dijalankan</legend>
            <div class="flex flex-wrap gap-2">
                @foreach($toolNames as $tool)
                    @php($selected = in_array($tool, $profileForm['tools'] ?? [], true))
                    <label class="inline-flex cursor-pointer items-center gap-2 rounded-lg border px-3 py-1.5 mono text-xs transition-colors {{ $selected ? 'border-teal-400/70 bg-teal-950/35 text-teal-100' : 'border-white/[0.09] bg-white/[0.02] text-zinc-300 hover:border-white/[0.20]' }}">
                        <input type="checkbox" wire:model.live="profileForm.tools" value="{{ $tool }}" class="sr-only">
                        <span class="status-dot {{ $selected ? 'bg-teal-400' : 'bg-zinc-600' }}"></span>
                        {{ $tool }}
                    </label>
                @endforeach
            </div>
        </fieldset>
        <div class="mt-6 flex items-center justify-end gap-3 border-t border-white/[0.07] pt-5">
            <button type="button" class="btn-ghost" wire:click="$set('showProfileForm', false)">Batal</button>
            <button type="submit" class="btn-primary">Simpan profil</button>
        </div>
    </form>
@endif
<div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
    @forelse($profiles as $profile)
        <article class="panel flex flex-col p-6">
            <div class="flex items-center justify-between">
                <span class="feature-icon mb-0"><x-jejaksa.icon name="settings" /></span>
                <span class="badge badge-neutral uppercase">{{ $profile->tipe }}</span>
            </div>
            <h2 class="mt-5 text-base font-semibold">{{ $profile->nama }}</h2>
            <p class="mt-1.5 min-h-10 text-xs leading-6 muted">{{ $profile->deskripsi }}</p>
            <div class="my-5 flex flex-wrap gap-1.5">
                @foreach($profile->pengaturan['tools'] ?? [] as $tool)
                    <span class="badge badge-neutral mono">{{ $tool }}</span>
                @endforeach
            </div>
            <div class="mt-auto flex items-center justify-between gap-3 border-t border-white/[0.06] pt-4">
                <p class="text-xs muted">{{ count($profile->pengaturan['tools'] ?? []) }} tool · {{ $profile->scans_count }} scan</p>
                @can('scans.run')
                    <a href="{{ route('scans.create', ['profile' => $profile->id]) }}" class="text-link inline-flex items-center gap-1.5" wire:navigate>Pakai<x-jejaksa.icon name="arrow" size="14" /></a>
                @endcan
            </div>
        </article>
    @empty
        <div class="panel md:col-span-2 xl:col-span-3"><div class="empty"><h3>Belum ada profil scan</h3><p>Buat profil untuk memilih kombinasi tool yang dijalankan.</p></div></div>
    @endforelse
</div>
