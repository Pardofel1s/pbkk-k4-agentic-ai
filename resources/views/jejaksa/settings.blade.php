<div class="page-head">
    <div>
        <h1 class="page-title">Pengaturan & Personalisasi</h1>
        <p class="page-description">Akun Anda, konfigurasi AI, kontrol tool DAST, dan daftar izin host lokal Jejaksa.</p>
    </div>
</div>
@php
    $apiKeySource = $llmConfig->apiKeySource();
    $apiKeyLabel = match ($apiKeySource) {
        'database' => 'Tersimpan di aplikasi',
        'env' => 'Dari .env server',
        default => 'API key kosong',
    };
@endphp
<div class="grid gap-6 xl:grid-cols-[1fr_320px]">
    <div class="space-y-6">
        <section class="panel p-6">
            <h2 class="font-semibold">Akun & profil</h2>
            <p class="mt-2 text-sm muted">{{ auth()->user()->name }} · {{ auth()->user()->email }} · <span class="capitalize">{{ auth()->user()->getRoleNames()->implode(', ') }}</span></p>
            <a class="btn-secondary mt-5" href="{{ route('profile') }}" wire:navigate>Edit profil & keamanan<x-jejaksa.icon name="arrow" size="16" /></a>
        </section>

        @if($canManageLlm)
            <section class="panel p-6">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="font-semibold">Konfigurasi AI (LLM)</h2>
                        <p class="mt-1 text-xs muted">Atur API key, endpoint gateway, model, dan Ollama lokal langsung dari aplikasi tanpa membuka file .env.</p>
                    </div>
                    <x-jejaksa.badge :value="$llmConfig->hasApiKey() ? 'active' : 'failed'" :label="$apiKeyLabel" />
                </div>

                @if($llmTestResult)
                    <div role="status" class="mt-5 rounded-lg border p-4 text-sm {{ $llmTestResult['ok'] ? 'border-teal-500/40 bg-teal-950/30 text-teal-100' : 'border-red-400/50 bg-red-950/30 text-red-200' }}">
                        <p class="font-semibold">{{ $llmTestResult['summary'] }}</p>
                        @if(! empty($llmTestResult['details']))
                            <ul class="mt-2 list-inside list-disc space-y-1 text-xs opacity-90">
                                @foreach($llmTestResult['details'] as $detail)
                                    <li>{{ $detail }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                @endif

                <form wire:submit="saveLlmSettings" class="mt-6 space-y-5">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <div class="field sm:col-span-2">
                            <label for="llm-base-url">Base URL gateway AI</label>
                            <input id="llm-base-url" type="url" class="mono" wire:model="llmForm.base_url" required placeholder="https://senopati.its.ac.id/llm-gateway/v1">
                            <p class="text-xs muted">Endpoint OpenAI-compatible (misalnya Senopati AI ITS atau provider lain).</p>
                        </div>
                        <div class="field">
                            <label for="llm-model">Model utama</label>
                            <input id="llm-model" type="text" class="mono" wire:model="llmForm.model" required maxlength="120" placeholder="qwen3:14b">
                        </div>
                        <div class="field">
                            <label for="llm-api-key">API key</label>
                            <input id="llm-api-key" type="password" class="mono" wire:model="llmForm.api_key" autocomplete="new-password" maxlength="500" placeholder="{{ $llmConfig->hasApiKey() ? 'Kosongkan untuk mempertahankan key saat ini' : 'Masukkan API key Anda' }}">
                            <p class="text-xs muted">Disimpan terenkripsi di SQLite lokal dan tidak pernah ditampilkan kembali.</p>
                        </div>
                    </div>

                    <div class="rounded-lg border border-slate-700/80 bg-slate-900/40 p-4">
                        <label class="flex cursor-pointer items-center gap-3 text-sm">
                            <input id="llm-ollama-enabled" type="checkbox" wire:model.live="llmForm.ollama_enabled" class="rounded">
                            <span>Aktifkan Ollama lokal sebagai penyedia utama (otomatis fallback ke gateway AI jika tidak aktif)</span>
                        </label>
                        @if($llmForm['ollama_enabled'])
                            <div class="mt-4 grid gap-4 sm:grid-cols-2">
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

                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-700 pt-5">
                        <div class="flex flex-wrap gap-3">
                            <button type="button" class="btn-secondary" wire:click="testLlmConnection" wire:loading.attr="disabled">Uji koneksi</button>
                            @if($llmConfig->hasStoredApiKey())
                                <button type="button" class="btn-secondary" wire:click="clearStoredLlmApiKey" wire:loading.attr="disabled">Hapus API key tersimpan</button>
                            @endif
                        </div>
                        <button type="submit" class="btn-primary" wire:loading.attr="disabled">Simpan konfigurasi AI<x-jejaksa.icon name="check" size="16" /></button>
                    </div>
                </form>
            </section>

            <section class="panel">
                <div class="panel-heading flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="font-semibold">Kontrol Tool DAST</h2>
                        <p class="mt-1 text-xs muted">Nyalakan atau matikan tool yang diizinkan berjalan di scan dan agent AI.</p>
                    </div>
                </div>
                <div class="divide-y divide-slate-700 px-6">
                    @foreach($tools as $tool)
                        <div class="flex flex-wrap items-center justify-between gap-3 py-4">
                            <div class="min-w-0">
                                <p class="text-sm font-medium mono">{{ $tool->nama }}</p>
                                <p class="mt-1 text-xs muted">{{ $tool->deskripsi }}</p>
                            </div>
                            <div class="flex items-center gap-3">
                                <x-jejaksa.badge :value="$tool->status ? 'active' : 'inactive'" />
                                <button type="button" class="btn-secondary" wire:click="toggleTool({{ $tool->id }})" wire:loading.attr="disabled">
                                    {{ $tool->status ? 'Nonaktifkan' : 'Aktifkan' }}
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="panel">
                <div class="panel-heading">
                    <h2 class="font-semibold">Daftar izin host lokal</h2>
                    <p class="mt-1 text-xs muted">Host baru otomatis masuk saat Anda mencentang konfirmasi kepemilikan di form Tambah Target. Cabut izin kapan saja di sini.</p>
                </div>
                <div class="divide-y divide-slate-700 px-6">
                    @forelse($allowedHosts as $host)
                        <div class="flex flex-wrap items-center justify-between gap-3 py-4">
                            <div class="min-w-0">
                                <p class="text-sm mono">{{ $host->host }}</p>
                            </div>
                            <div class="flex items-center gap-3">
                                <x-jejaksa.badge :value="$host->is_active ? 'active' : 'inactive'" />
                                <button type="button" class="btn-secondary" wire:click="toggleAllowedHost({{ $host->id }})" wire:loading.attr="disabled">
                                    {{ $host->is_active ? 'Cabut izin' : 'Aktifkan' }}
                                </button>
                            </div>
                        </div>
                    @empty
                        <p class="py-5 text-xs muted">Belum ada host terdaftar. Tambahkan target dengan konfirmasi kepemilikan untuk mengaktifkan host secara otomatis.</p>
                    @endforelse
                </div>
            </section>
        @endif

        <section class="panel">
            <div class="panel-heading"><h2 class="font-semibold">Layanan</h2></div>
            <div class="divide-y divide-slate-700 px-6">
                @foreach([
                    ['LLM', 'Model '.$llmConfig->model().' via '.(parse_url($llmConfig->baseUrl(), PHP_URL_HOST) ?: '—'), $llmConfig->hasApiKey() ? 'active' : 'failed', $apiKeyLabel],
                    ['Ollama lokal', 'Penyedia utama ('.$llmConfig->ollamaModel().'), gateway AI sebagai fallback', $llmConfig->ollamaEnabled() ? 'active' : 'inactive', $llmConfig->ollamaEnabled() ? 'Aktif' : 'Nonaktif'],
                    ['Antrean (queue)', 'Scan dan agent berjalan di worker: php artisan queue:work', 'active', config('queue.default')],
                    ['Host yang boleh diuji', $activeAllowedHosts->implode(', ') ?: 'Belum ada host aktif.', $activeAllowedHosts->isEmpty() ? 'inactive' : 'active', $activeAllowedHosts->count().' host'],
                    ['Batas agent', config('llm.max_steps').' langkah · '.config('llm.turn_timeout').' detik per giliran', 'active', 'Aktif'],
                ] as [$name, $description, $status, $label])
                    <div class="flex flex-wrap items-center justify-between gap-3 py-5">
                        <div class="min-w-0">
                            <p class="text-sm">{{ $name }}</p>
                            <p class="mt-1 break-all text-xs muted">{{ $description }}</p>
                        </div>
                        <x-jejaksa.badge :value="$status" :label="$label" />
                    </div>
                @endforeach
            </div>
        </section>
    </div>
    <aside class="space-y-5">
        <section class="panel p-6">
            <p class="eyebrow text-[10px]">Identitas visual</p>
            <img class="my-6 w-36" src="{{ asset('brand/jejaksa-logo-dark.svg') }}" alt="jejaksa" width="144" height="51">
            <h2 class="font-semibold">Midnight–Teal</h2>
            <div class="my-4 flex gap-2" aria-label="Palet warna">
                <span class="h-8 w-8 rounded border border-slate-600 bg-[#0B1220]" title="#0B1220"></span>
                <span class="h-8 w-8 rounded border border-slate-600 bg-[#111C2E]" title="#111C2E"></span>
                <span class="h-8 w-8 rounded bg-[#2DD4BF]" title="#2DD4BF"></span>
                <span class="h-8 w-8 rounded bg-[#67E8F9]" title="#67E8F9"></span>
            </div>
            <p class="text-xs leading-6 muted">Tema gelap Jejaksa. Reduced motion mengikuti preferensi sistem Anda.</p>
        </section>
        <div class="info-box">API key yang disimpan di aplikasi dienkripsi di database lokal dan tidak pernah ditampilkan kembali. Kosongkan kolom API key saat menyimpan jika tidak ingin mengubahnya.</div>
    </aside>
</div>
