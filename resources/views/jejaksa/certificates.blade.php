<div class="page-head">
    <div>
        <h1 class="page-title">Sertifikat</h1>
        <p class="page-description">Bukti lulus re-test yang terbit otomatis saat seluruh temuan terbuka telah ditutup.</p>
    </div>
</div>

<div class="max-w-4xl space-y-6">
    <details class="panel">
        <summary class="flex cursor-pointer list-none items-center justify-between gap-4 px-5 py-3.5 text-sm font-medium text-zinc-200">
            <span class="inline-flex items-center gap-2.5">
                <x-jejaksa.icon name="award" size="16" class="text-teal-300" />
                Syarat penerbitan otomatis
            </span>
            <x-jejaksa.icon name="chevron" size="14" class="muted" />
        </summary>
        <ul class="grid gap-3 border-t border-white/[0.06] px-5 py-4 text-xs text-zinc-300 sm:grid-cols-2">
            <li class="flex items-start gap-2.5"><x-jejaksa.icon name="check" class="mt-0.5 shrink-0 text-teal-400" size="14" />Scan adalah re-test dan berstatus selesai.</li>
            <li class="flex items-start gap-2.5"><x-jejaksa.icon name="check" class="mt-0.5 shrink-0 text-teal-400" size="14" />Semua tool pada profil scan berhasil dijalankan.</li>
            <li class="flex items-start gap-2.5"><x-jejaksa.icon name="check" class="mt-0.5 shrink-0 text-teal-400" size="14" />Tidak ada temuan terbuka atau terkonfirmasi.</li>
            <li class="flex items-start gap-2.5"><x-jejaksa.icon name="lock" class="mt-0.5 shrink-0 text-teal-400" size="14" />Terbit otomatis satu sertifikat per scan.</li>
        </ul>
    </details>

    @if($candidates->isNotEmpty())
        <section class="panel">
            <div class="panel-heading">
                <h2 class="text-sm font-semibold">Re-test selesai tanpa sertifikat</h2>
                <span class="text-xs muted">{{ $candidates->count() }} scan</span>
            </div>
            <div class="divide-y divide-white/[0.06]">
                @foreach($candidates as $scan)
                    <div class="flex items-center justify-between gap-4 px-5 py-3.5 text-sm">
                        <a class="min-w-0 flex-1" href="{{ route('scans.show', $scan) }}" wire:navigate>
                            <span class="block truncate font-medium text-zinc-100">{{ $scan->target->nama }}</span>
                            <span class="mt-0.5 block text-xs {{ $scan->unresolved_count ? 'text-amber-200' : 'muted' }}">Scan #{{ $scan->id }} · {{ $scan->unresolved_count }} temuan belum ditutup</span>
                        </a>
                        @can('create', App\Models\Certificate::class)
                            <button type="button" class="btn-primary shrink-0 text-xs" wire:click="issueCertificate({{ $scan->id }})" @disabled($scan->unresolved_count) wire:loading.attr="disabled">Terbitkan</button>
                        @endcan
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @forelse($certificates as $certificate)
        <section class="relative overflow-hidden rounded-xl border border-teal-800/70 bg-[#0d2029] p-8 text-center md:p-12">
            <img class="relative mx-auto w-32" src="{{ asset('brand/jejaksa-logo-dark.svg') }}" alt="jejaksa" width="128" height="45">
            <p class="mt-7 text-[10px] uppercase tracking-[.3em] text-teal-200">{{ $certificate->nomor }}</p>
            <h2 class="mt-4 font-serif text-3xl">Sertifikat Lulus Uji Penetrasi</h2>
            <div class="relative my-7 border-y border-teal-800/70 py-7">
                <p class="text-xs muted">Diberikan kepada</p>
                <p class="mt-2.5 text-2xl font-semibold">{{ $certificate->scan->target->nama }}</p>
                <p class="mt-1.5 mono text-xs text-teal-200">{{ $certificate->scan->target->base_url }}</p>
                <p class="mx-auto mt-5 max-w-md text-xs leading-6 muted">Re-test #{{ $certificate->scan_id }} tidak menyisakan temuan terbuka pada ruang lingkup dan waktu pengujian. Sertifikat tidak menyatakan aplikasi bebas dari seluruh kerentanan.</p>
            </div>
            <div class="flex justify-between gap-4 text-left text-[11px] muted">
                <span>Diterbitkan: {{ $certificate->issued_at->translatedFormat('d M Y') }}</span>
                <span>Berlaku hingga: {{ $certificate->due_date?->translatedFormat('d M Y') ?? '—' }}</span>
            </div>
        </section>
    @empty
        <div class="panel">
            <div class="empty">
                <x-jejaksa.icon name="award" class="mx-auto muted" size="28" />
                <h3>Belum ada sertifikat</h3>
                <p>Perbaiki temuan lalu jalankan re-test. Sertifikat terbit otomatis saat seluruh tool berhasil dan tidak ada temuan terbuka.</p>
            </div>
        </div>
    @endforelse
</div>
