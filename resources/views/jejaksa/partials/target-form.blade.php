<form wire:submit="saveTarget" class="grid gap-6 xl:grid-cols-[1fr_300px]">
    <div class="panel p-6">
        <h2 class="mb-6 text-base font-semibold">Informasi target</h2>
        <div class="grid gap-5 sm:grid-cols-2">
            <div class="field">
                <label for="target-name">Nama target</label>
                <input id="target-name" wire:model="targetForm.nama" required maxlength="100" placeholder="Contoh: Portal Nasabah Staging">
            </div>
            <div class="field">
                <label for="environment">Lingkungan</label>
                <select id="environment" wire:model="targetForm.lingkungan">
                    <option value="staging">Staging</option>
                    <option value="uat">UAT</option>
                </select>
                <p class="text-xs muted">Hanya staging/UAT: pengujian tidak boleh mengganggu pengguna produksi.</p>
            </div>
            <div class="field sm:col-span-2">
                <label for="target-url">Base URL</label>
                <input id="target-url" type="url" wire:model="targetForm.base_url" required placeholder="https://staging.contoh.co.id">
                <p class="text-xs muted">Gunakan HTTP/HTTPS. Jangan sertakan password atau token di URL.</p>
            </div>
            @if((bool) config('nativephp-internal.running', false))
                <div class="sm:col-span-2 rounded-lg border border-slate-700/80 bg-slate-900/40 p-4">
                    <label class="flex cursor-pointer items-start gap-3 text-sm">
                        <input id="target-confirm-ownership" type="checkbox" wire:model="targetForm.confirm_ownership" class="mt-0.5 rounded">
                        <span>
                            Saya pemilik sistem ini atau memiliki izin tertulis untuk mengujinya
                            <span class="mt-1 block text-xs muted">Jika dicentang, host pada Base URL otomatis diaktifkan di daftar izin lokal. Anda bisa mencabutnya kapan saja di Pengaturan.</span>
                        </span>
                    </label>
                </div>
            @endif
            <div class="field">
                <label for="scope-include">Domain tambahan dalam scope</label>
                <textarea id="scope-include" rows="3" class="mono" wire:model="targetForm.include" placeholder="api.contoh.co.id&#10;*.staging.contoh.co.id"></textarea>
                <p class="text-xs muted">Satu pola per baris. Host base URL selalu termasuk.</p>
            </div>
            <div class="field">
                <label for="scope-exclude">Domain yang dikecualikan</label>
                <textarea id="scope-exclude" rows="3" class="mono" wire:model="targetForm.exclude" placeholder="payment.contoh.co.id"></textarea>
                <p class="text-xs muted">Pengecualian selalu menang atas pola dalam scope.</p>
            </div>
        </div>
        <div class="mt-7 flex flex-wrap justify-end gap-3 border-t border-slate-700 pt-5">
            <a class="btn-secondary" href="{{ $record ? route('targets.show', $record) : route('targets.index') }}" wire:navigate>Batal</a>
            <button class="btn-primary" type="submit" wire:loading.attr="disabled">Simpan target<x-jejaksa.icon name="check" size="16" /></button>
        </div>
    </div>
    <aside class="space-y-4">
        <div class="info-box">
            <x-jejaksa.icon name="shield" class="mb-3" />
            <h3 class="font-semibold">Scope adalah batas.</h3>
            <p class="mt-2 leading-6">Tool dan agent AI menolak request ke host di luar scope, termasuk lewat redirect.</p>
        </div>
        <div class="panel p-5 text-xs leading-6 muted">
            <h3 class="mb-2 font-semibold text-slate-200">Izin host</h3>
            @if((bool) config('nativephp-internal.running', false))
                Centang konfirmasi kepemilikan untuk mengaktifkan host lokal. Izin dapat dicabut melalui Pengaturan.
            @else
                Host harus diaktifkan Admin sebelum target bisa disimpan.
            @endif
            Setelah ada riwayat scan, Base URL dan scope dikunci agar laporan lama tetap akurat.
        </div>
    </aside>
</form>
