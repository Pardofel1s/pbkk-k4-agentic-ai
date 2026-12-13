<?php

use App\Models\ArtexMission;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Target;
use App\Services\Agent\StartAgentTurn;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Parser\MarkdownParser;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;

new #[Layout('layouts.app')] class extends Component
{
    #[Locked]
    public ?int $sessionId = null;

    public int $targetId = 0;

    public string $prompt = '';

    public string $newSessionModel = '';

    public function mount(): void
    {
        $this->newSessionModel = config('demo.default_model');

        // Default to the newest verified target the user can scan.
        $this->targetId = (int) $this->scannableTargets()->value('id');
        $this->sessionId = (int) ($this->sessions()->value('id') ?: 0) ?: null;
    }

    #[On('agent-session-selected')]
    public function selectSession(int $sessionId): void
    {
        abort_unless($this->sessions()->whereKey($sessionId)->exists(), 404);

        $this->sessionId = $sessionId;
    }

    #[On('agent-session-new')]
    public function startSession(): void
    {
        $this->authorize('create', ChatSession::class);

        $model = config('llm.model');
        if (config('demo.enabled')) {
            $model = $this->validate([
                'newSessionModel' => ['required', Rule::in(array_keys(config('demo.models')))],
            ])['newSessionModel'];
        }

        $this->sessionId = auth()->user()->chatSessions()->create([
            'model_llm' => $model,
        ])->id;
        $this->prompt = '';

        $this->dispatch('agent-session-created', sessionId: $this->sessionId);
    }

    public function send(StartAgentTurn $agent): void
    {
        $session = $this->currentSession();
        abort_if($session === null, 404);

        $target = Target::query()->findOrFail($this->targetId);

        try {
            $agent->handle(auth()->user(), $session, $target, $this->prompt);
        } catch (ValidationException $e) {
            throw $e;
        }

        $this->prompt = '';
    }

    public function with(): array
    {
        $session = $this->currentSession();
        $messages = $session
            ? $session->chatMessages()->with(['toolCalls.tool'])->oldest('id')->get()
            : collect();

        return [
            'targets' => $this->scannableTargets()->get(),
            'session' => $session,
            'messages' => $messages,
            'codeBlocks' => $this->codeBlocks($messages),
            'busy' => $session ? StartAgentTurn::isBusy($session) : false,
        ];
    }

    /**
     * @param  iterable<ChatMessage>  $messages
     * @return list<array{language: string, code: string}>
     */
    private function codeBlocks(iterable $messages): array
    {
        $blocks = [];
        $parser = null;

        foreach ($messages as $message) {
            if ($message->role !== 'user' || (! str_contains($message->isi, '```') && ! str_contains($message->isi, '~~~'))) {
                continue;
            }

            $parser ??= new MarkdownParser((new Environment)->addExtension(new CommonMarkCoreExtension));
            foreach ($parser->parse($message->isi)->iterator() as $node) {
                if ($node instanceof FencedCode) {
                    $blocks[] = [
                        'language' => ($node->getInfoWords()[0] ?? '') ?: 'Teks',
                        'code' => $node->getLiteral(),
                    ];
                }
            }
        }

        return $blocks;
    }

    private function sessions()
    {
        return auth()->user()->chatSessions()->latest('id');
    }

    private function scannableTargets()
    {
        return auth()->user()->targets()->where('status_verifikasi', Target::VERIFIED)->orderByDesc('id');
    }

    private function currentSession(): ?ChatSession
    {
        if ($this->sessionId === null) {
            return null;
        }

        $session = ChatSession::query()->find($this->sessionId);

        if ($session === null || auth()->user()->cannot('view', $session)) {
            return null;
        }

        return $session;
    }
}; ?>

<div class="ai-canvas" x-data="{ codeOpen: false }">
    <section class="ai-main" aria-label="Ruang obrolan asisten AI">
        <header class="ai-topbar">
            <div class="flex min-w-0 items-center gap-3">
                <div class="ai-mode-switch" role="navigation" aria-label="Mode asisten AI">
                    <a href="{{ route('agent.chat') }}" wire:navigate class="ai-mode-pill is-active" aria-current="page">Chat AI</a>
                    @can('viewAny', \App\Models\ArtexMission::class)
                        <a href="{{ route('artex.console') }}" wire:navigate class="ai-mode-pill">ARTEX</a>
                    @endcan
                </div>

                @if($session)
                    <span class="hidden truncate text-xs font-medium text-neutral-200 md:inline">{{ $session->judul ?? 'Sesi #'.$session->id }}</span>
                    <span class="hidden mono text-[11px] text-neutral-500 sm:inline">
                        {{ $session->model_llm ?? config('llm.model') }}
                    </span>
                @endif

                @if($busy)
                    <x-jejaksa.badge value="warning" label="Memproses…" />
                @endif
            </div>

            <div class="flex shrink-0 items-center gap-1.5">
                @can('create', App\Models\ChatSession::class)
                    @if(config('demo.enabled'))
                        <div>
                            <label for="agent-demo-model" class="sr-only">Model sesi baru</label>
                            <select id="agent-demo-model" wire:model="newSessionModel" class="ai-ghost-select">
                                @foreach(config('demo.models') as $id => $label)
                                    <option value="{{ $id }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('newSessionModel')
                                <p role="alert" class="mt-1 text-[11px] text-neutral-200">{{ $message }}</p>
                            @enderror
                        </div>
                    @endif
                @endcan

                <button
                    type="button"
                    @click="codeOpen = !codeOpen"
                    class="ai-ghost-btn"
                    :class="{ 'is-active': codeOpen }"
                    :aria-expanded="codeOpen"
                >
                    <x-jejaksa.icon name="code" size="13" />
                    <span>Kode</span>
                    <span class="mono text-[11px] text-neutral-500">{{ count($codeBlocks) }}</span>
                </button>
            </div>
        </header>

        @if($session === null)
            <div class="ai-stream flex items-center">
                <div class="ai-stream-inner py-8">
                    <p class="mono text-[11px] uppercase tracking-[0.16em] text-neutral-500">Jejaksa · Asisten DAST</p>
                    <h2 class="mt-3 text-[30px] font-medium leading-[1.18] tracking-[-0.035em] text-white">Mulai sesi pengujian</h2>
                    <p class="mt-2.5 max-w-md text-[14px] leading-relaxed text-neutral-400">Buat sesi baru, pilih target berstatus verified, lalu jalankan pemeriksaan keamanan web secara interaktif.</p>
                    @can('create', App\Models\ChatSession::class)
                        <button wire:click="startSession" wire:loading.attr="disabled" type="button" class="btn-primary mt-6 text-xs">
                            <x-jejaksa.icon name="plus" size="14" />Sesi baru
                        </button>
                    @endcan
                </div>
            </div>
        @else
            <div @if($busy) wire:poll.3s @endif class="ai-stream" aria-label="Riwayat percakapan">
                <div class="ai-stream-inner space-y-7">
                    @forelse($messages as $message)
                        @if($message->role === 'user')
                            <div wire:key="chat-msg-{{ $message->id }}" class="flex flex-col items-end">
                                <div class="ai-user-msg whitespace-pre-wrap">{{ $message->isi }}</div>
                            </div>
                        @else
                            <div wire:key="chat-msg-{{ $message->id }}" class="ai-assistant-row">
                                <span class="ai-assistant-mark" aria-hidden="true">
                                    <x-jejaksa.icon name="sparkles" size="15" />
                                </span>
                                <div class="min-w-0 flex-1 space-y-3">
                                    @if($message->isi !== '')
                                        {{-- LLM output is untrusted: raw HTML is stripped and unsafe links dropped before rendering. --}}
                                        <div class="chat-md text-[14.5px] leading-[1.75] text-neutral-200">{!! \Illuminate\Support\Str::markdown($message->isi, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                                    @endif

                                    @foreach($message->toolCalls as $toolCall)
                                        <details wire:key="chat-tool-{{ $toolCall->id }}" class="ai-tool-step">
                                            <summary>
                                                <div class="flex min-w-0 items-center gap-2.5">
                                                    <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $toolCall->status === 'success' ? 'bg-white' : ($toolCall->status === 'failed' ? 'bg-neutral-500' : 'bg-neutral-300') }}"></span>
                                                    <span class="mono text-[12px] font-medium text-white">tool · {{ $toolCall->tool?->nama ?? '—' }}</span>
                                                </div>
                                                <span class="mono text-[11px] text-neutral-500">({{ $toolCall->status }})</span>
                                            </summary>
                                            @if($toolCall->hasil)
                                                <div class="border-t border-white/[0.06] bg-[#070708] p-3">
                                                    <pre class="max-h-56 overflow-auto whitespace-pre-wrap text-[11px] leading-relaxed text-neutral-300">{{ \Illuminate\Support\Str::limit(($toolCall->hasil['output'] ?? json_encode($toolCall->hasil)), 1200) }}</pre>
                                                </div>
                                            @endif
                                        </details>
                                    @endforeach
                                </div>
                            </div>
                        @endif
                    @empty
                        <div class="py-12">
                            <p class="mono text-[11px] uppercase tracking-[0.16em] text-neutral-500">Sesi aktif</p>
                            <h2 class="mt-2.5 text-[28px] font-medium tracking-[-0.035em] text-white">Apa yang ingin diperiksa?</h2>
                            <p class="mt-2 text-[14px] text-neutral-400">Tulis instruksi pengujian pada target berizin untuk memulai.</p>
                        </div>
                    @endforelse

                    @if($busy)
                        <div class="ai-assistant-row">
                            <span class="ai-assistant-mark animate-pulse" aria-hidden="true">
                                <x-jejaksa.icon name="sparkles" size="15" />
                            </span>
                            <p class="pt-0.5 text-xs text-neutral-400">Agent sedang memanggil tool…</p>
                        </div>
                    @endif
                </div>
            </div>

            <div class="ai-composer-wrap">
                <form wire:submit="send" class="ai-composer">
                    @error('prompt')
                        <div role="alert" class="mb-2 rounded-lg border border-white/[0.14] bg-white/[0.04] px-3 py-1.5 text-xs text-neutral-200">{{ $message }}</div>
                    @enderror

                    <label for="agent-prompt" class="sr-only">Pesan untuk agent</label>
                    <textarea
                        id="agent-prompt"
                        wire:model="prompt"
                        wire:loading.attr="disabled"
                        wire:target="send"
                        rows="2"
                        required
                        maxlength="4000"
                        class="ai-input"
                        placeholder="Periksa header keamanan HTTP pada target ini…"
                        @disabled($busy)
                        @keydown.ctrl.enter.prevent="$el.closest('form').requestSubmit()"
                        @keydown.meta.enter.prevent="$el.closest('form').requestSubmit()"
                    ></textarea>

                    <div class="flex items-center justify-between gap-2 border-t border-white/[0.06] pt-2">
                        <div class="flex items-center gap-1 min-w-0">
                            <label for="agent-target" class="sr-only">Target</label>
                            <select id="agent-target" wire:model="targetId" class="ai-ghost-select">
                                @foreach($targets as $target)
                                    <option value="{{ $target->id }}">{{ $target->nama }}</option>
                                @endforeach
                            </select>
                        </div>

                        <button
                            type="submit"
                            class="ai-send-btn"
                            wire:loading.attr="disabled"
                            wire:target="send"
                            @disabled($busy)
                            aria-label="Kirim"
                            title="Kirim (Ctrl+Enter)"
                        >
                            <span wire:loading.remove wire:target="send">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5M5 12l7-7 7 7" /></svg>
                            </span>
                            <span wire:loading wire:target="send">
                                <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3"></circle><path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 0 1 8-8v3a5 5 0 0 0-5 5H4z"></path></svg>
                            </span>
                        </button>
                    </div>
                </form>
                <p class="ai-composer-note">Hanya target berizin · jangan masukkan kredensial sensitif</p>
            </div>
        @endif
    </section>

    {{-- Hidden-by-default Code Drawer (opens on click) --}}
    <aside x-cloak x-show="codeOpen" aria-labelledby="chat-code-heading" class="ai-drawer">
        <div class="flex items-center justify-between border-b border-white/[0.06] px-4 py-3">
            <h2 id="chat-code-heading" class="text-[11px] font-medium uppercase tracking-[0.14em] text-neutral-300">Kode dari Anda</h2>
            <button type="button" @click="codeOpen = false" class="icon-btn !h-7 !w-7" aria-label="Tutup panel kode">
                <x-jejaksa.icon name="close" size="14" />
            </button>
        </div>
        <div class="flex-1 space-y-3 overflow-y-auto p-3.5">
            @forelse($codeBlocks as $block)
                <figure class="min-w-0 overflow-hidden rounded-xl border border-white/[0.07] bg-[#050506]">
                    <figcaption class="break-words border-b border-white/[0.06] px-3 py-2 text-[11px] mono text-neutral-400">{{ $block['language'] }}</figcaption>
                    <pre tabindex="0" class="max-h-80 overflow-auto p-3 text-xs text-neutral-200"><code>{{ $block['code'] }}</code></pre>
                </figure>
            @empty
                <p class="px-1 py-8 text-center text-xs text-neutral-500">Kirim blok kode Markdown dengan tiga backtick untuk menampilkannya di sini.</p>
            @endforelse
        </div>
    </aside>
</div>
