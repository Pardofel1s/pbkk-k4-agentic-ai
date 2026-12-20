<div class="page-head">
    <div>
        <h1 class="page-title">Pengaturan</h1>
        <p class="page-description">Konfigurasi AI, kontrol tool DAST, dan daftar izin host lokal.</p>
    </div>
</div>
@php
    $apiKeySource = $llmConfig->apiKeySource();
    $apiKeyLabel = match ($apiKeySource) {
        'database' => 'Tersimpan di aplikasi',
        'env' => 'Dari .env server',
        default => 'Belum diatur',
    };
    $activeToolsCount = $tools->where('status', true)->count();
    $activeHostsCount = $allowedHosts->where('is_active', true)->count();
@endphp
<div class="max-w-3xl space-y-6">
    @if($canManageLlm)
        <section class="panel p-6">
            <div class="flex items-start justify-between gap-4">
                <div class="min-w-0">
                    <h2 class="text-base font-semibold">Konfigurasi AI (LLM)</h2>
                    <p class="mt-1 text-xs muted">Atur gateway AI, model, API key, dan Ollama lokal langsung dari aplikasi.</p>
                </div>
                <span class="inline-flex shrink-0 items-center gap-2 rounded-full border border-white/10 bg-white/[0.03] px-3 py-1 text-xs text-zinc-200">
                    <span class="status-dot {{ $llmConfig->hasApiKey() ? 'bg-teal-400' : 'bg-zinc-500' }}"></span>
                    {{ $apiKeyLabel }}
                </span>
            </div>

            @if($llmTestResult)
                <div role="status" class="mt-5 rounded-lg border px-4 py-3 text-sm {{ $llmTestResult['ok'] ? 'border-teal-500/40 bg-teal-950/30 text-teal-100' : 'border-red-400/40 bg-red-950/30 text-red-200' }}">
                    <p class="font-medium">{{ $llmTestResult['summary'] }}</p>
                    @if(! empty($llmTestResult['details']))
                        <ul class="mt-1.5 list-inside list-disc space-y-0.5 text-xs opacity-85">
                            @foreach($llmTestResult['details'] as $detail)
                                <li>{{ $detail }}</li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            @endif

            <form wire:submit="saveLlmSettings" class="mt-6 space-y-5">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="field sm:col-span-2">
                        <label for="llm-base-url">Base URL gateway AI</label>
                        <input id="llm-base-url" type="url" class="mono" wire:model="llmForm.base_url" required placeholder="https://senopati.lab-alpro.com/llm-gateway/v1">
                    </div>
                    <div class="field">
                        <label for="llm-model">Model utama</label>
                        <input id="llm-model" type="text" class="mono" wire:model="llmForm.model" required maxlength="120" placeholder="qwen3.5:35b">
                    </div>
                    <div class="field">
                        <label for="llm-api-key">API key</label>
                        <input id="llm-api-key" type="password" class="mono" wire:model="llmForm.api_key" autocomplete="new-password" maxlength="500" placeholder="{{ $llmConfig->hasApiKey() ? 'Kosongkan untuk tetap pakai key saat ini' : 'Masukkan API key' }}">
                    </div>
                </div>

                <div class="rounded-lg border border-white/[0.07] bg-white/[0.02] p-4">
                    <div class="flex items-center justify-between gap-4">
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-zinc-100">Ollama lokal</p>
                            <p class="mt-0.5 text-xs muted">Coba Ollama lokal lebih dulu sebelum fallback ke gateway AI.</p>
                        </div>
                        <button
                            id="llm-ollama-enabled"
                            type="button"
                            role="switch"
                            aria-checked="{{ $llmForm['ollama_enabled'] ? 'true' : 'false' }}"
                            aria-label="Aktifkan Ollama lokal"
                            wire:click="$toggle('llmForm.ollama_enabled')"
                            class="toggle-switch"
                        >
                            <span class="toggle-switch-thumb"></span>
                        </button>
                    </div>
                    @if($llmForm['ollama_enabled'])
                        <div class="mt-4 grid gap-4 border-t border-white/[0.06] pt-4 sm:grid-cols-2">
                            <div class="field">
                                <label for="llm-ollama-url">Base URL Ollama</label>
                                <input id="llm-ollama-url" type="url" class="mono" wire:model="llmForm.ollama_base_url" required placeholder="http://127.0.0.1:11434/v1">
                            </div>
                            <div class="field">
                                <label for="llm-ollama-model">Model Ollama</label>
                                <input id="llm-ollama-model" type="text" class="mono" wire:model="llmForm.ollama_model" required maxlength="120" placeholder="qwen3:14b">
                            </div>
                        </div>
                    @endif
                </div>

                <div class="flex flex-wrap items-center justify-between gap-3 border-t border-white/[0.07] pt-5">
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="button" class="btn-secondary" wire:click="testLlmConnection" wire:loading.attr="disabled">Uji koneksi</button>
                        @if($llmConfig->hasStoredApiKey())
                            <button type="button" class="btn-ghost text-xs" wire:click="clearStoredLlmApiKey" wire:loading.attr="disabled">Hapus API key tersimpan</button>
                        @endif
                    </div>
                    <button type="submit" class="btn-primary" wire:loading.attr="disabled">Simpan konfigurasi AI<x-jejaksa.icon name="check" size="16" /></button>
                </div>
                <p class="text-xs muted">API key disimpan terenkripsi di database lokal SQLite dan tidak pernah ditampilkan kembali.</p>
            </form>
        </section>

        <section class="panel">
            <div class="panel-heading">
                <div>
                    <h2 class="text-base font-semibold">Kontrol Tool DAST</h2>
                    <p class="mt-0.5 text-xs muted">Pilih tool yang boleh dijalankan oleh scan dan agent AI.</p>
                </div>
                <span class="text-xs muted">{{ $activeToolsCount }} / {{ $tools->count() }} aktif</span>
            </div>
            <div class="divide-y divide-white/[0.06]">
                @foreach($tools as $tool)
                    <div class="flex items-center justify-between gap-6 px-5 py-3.5">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm font-medium mono {{ $tool->status ? 'text-zinc-100' : 'text-zinc-500' }}">{{ $tool->nama }}</p>
                            <p class="mt-0.5 line-clamp-1 text-xs muted">{{ $tool->deskripsi }}</p>
                        </div>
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
                    </div>
                @endforeach
            </div>
        </section>

        <section class="panel">
            <div class="panel-heading">
                <div>
                    <h2 class="text-base font-semibold">Daftar izin host lokal</h2>
                    <p class="mt-0.5 text-xs muted">Terisi otomatis saat Anda mencentang konfirmasi kepemilikan di form Tambah Target.</p>
                </div>
                <span class="text-xs muted">{{ $activeHostsCount }} aktif</span>
            </div>
            <div class="divide-y divide-white/[0.06]">
                @forelse($allowedHosts as $host)
                    <div class="flex items-center justify-between gap-6 px-5 py-3.5">
                        <div class="min-w-0 flex-1">
                            <p class="truncate text-sm mono {{ $host->is_active ? 'text-zinc-100' : 'text-zinc-500' }}">{{ $host->host }}</p>
                        </div>
                        <button
                            type="button"
                            role="switch"
                            aria-checked="{{ $host->is_active ? 'true' : 'false' }}"
                            aria-label="Ubah izin host {{ $host->host }}"
                            wire:click="toggleAllowedHost({{ $host->id }})"
                            wire:loading.attr="disabled"
                            class="toggle-switch"
                        >
                            <span class="toggle-switch-thumb"></span>
                        </button>
                    </div>
                @empty
                    <p class="px-5 py-5 text-xs muted">Belum ada host terdaftar. Tambahkan target dengan konfirmasi kepemilikan untuk mengaktifkan host secara otomatis.</p>
                @endforelse
            </div>
        </section>
    @else
        <p class="muted text-sm">Pengaturan AI, tool, dan izin host dikelola melalui Portal Admin.</p>
    @endif

    <section class="panel flex flex-wrap items-center justify-between gap-4 px-5 py-4">
        <div class="min-w-0">
            <p class="text-sm font-medium text-zinc-100">{{ auth()->user()->name }}</p>
            <p class="mt-0.5 text-xs muted">{{ auth()->user()->email }}</p>
        </div>
        <a class="btn-secondary" href="{{ route('profile') }}" wire:navigate>Edit profil & keamanan<x-jejaksa.icon name="arrow" size="15" /></a>
    </section>
</div>
