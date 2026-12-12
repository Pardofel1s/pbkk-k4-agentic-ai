<?php

use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Scan;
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

<div>
    <div class="page-head">
        <div>
            <h1 class="page-title">Asisten AI</h1>
            @if(config('demo.enabled'))
                <p class="page-description">Pilih model Senopati saat membuat sesi chat.</p>
            @else
                <p class="page-description">Prompt dikirim ke {{ config('llm.model') }}. Agent memanggil tool DAST pada target berizin.</p>
            @endif
        </div>
        @can('create', App\Models\ChatSession::class)
            <div class="flex flex-wrap items-center gap-3">
                @if(config('demo.enabled'))
                    <div>
                        <label for="agent-demo-model" class="sr-only">Model sesi baru</label>
                        <select id="agent-demo-model" wire:model="newSessionModel">
                            @foreach(config('demo.models') as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('newSessionModel')
                            <p role="alert" class="text-xs">{{ $message }}</p>
                        @enderror
                    </div>
                @endif
                <button wire:click="startSession" wire:loading.attr="disabled" type="button" class="btn-primary">
                    <x-jejaksa.icon name="plus" size="17" />Sesi baru
                </button>
            </div>
        @endcan
    </div>

    <div class="rounded-lg border border-teal-700 bg-teal-950/30 p-3 text-xs text-teal-100 mb-6">
        @if(config('demo.enabled'))
            Mode presentasi: chat Senopati dan riwayat sesi. Tool pemindaian nonaktif.
        @else
            Terhubung ke LLM dan tool DAST sungguhan. Hanya target berstatus <strong>verified</strong> yang bisa diuji.
        @endif
    </div>

    @error('prompt')
        <div role="alert" class="mb-4 rounded-lg border border-amber-500/50 bg-amber-950/30 p-3 text-sm text-amber-200">{{ $message }}</div>
    @enderror

    <div class="grid gap-5 lg:grid-cols-[220px_minmax(0,1fr)] xl:grid-cols-[220px_minmax(0,1fr)_minmax(240px,0.65fr)]">
        <livewire:agent.session-sidebar :session-id="$sessionId" />

        <section class="panel min-w-0">
            @if($session === null)
                <div class="empty py-24">
                    <h2 class="text-2xl font-semibold tracking-tight">Mulai sesi pengujian</h2>
                    <p>Buat sesi baru, pilih target berizin, lalu tulis tujuan pengujian.</p>
                </div>
            @else
                <div class="panel-heading">
                    <div>
                        <h2 class="text-sm font-semibold">{{ $session->judul ?? 'Sesi #'.$session->id }}</h2>
                        <p class="mt-1 text-[10px] muted">Model: {{ $session->model_llm }}</p>
                    </div>
                    @if($busy)<x-jejaksa.badge value="warning" label="Agent memproses…" />@endif
                </div>

                <div @if($busy) wire:poll.3s @endif class="space-y-6 p-5 md:p-7" aria-label="Riwayat percakapan">
                    @forelse($messages as $message)
                        <div>
                            <p class="mb-2 text-[10px] uppercase tracking-widest muted {{ $message->role === 'user' ? 'text-right' : '' }}">
                                {{ $message->role === 'user' ? 'Anda' : 'Jejaksa' }}
                            </p>
                            @if($message->isi !== '' && $message->role === 'user')
                                <div class="chat-bubble user whitespace-pre-wrap">{{ $message->isi }}</div>
                            @elseif($message->isi !== '')
                                {{-- LLM output is untrusted: raw HTML is stripped and unsafe links dropped before rendering. --}}
                                <div class="chat-bubble chat-md">{!! \Illuminate\Support\Str::markdown($message->isi, ['html_input' => 'strip', 'allow_unsafe_links' => false]) !!}</div>
                            @endif
                            @foreach($message->toolCalls as $toolCall)
                                <div class="mt-2 rounded-lg border border-slate-700 bg-slate-900/60 p-3 text-xs">
                                    <p class="font-semibold text-teal-200">tool · {{ $toolCall->tool?->nama ?? '—' }} <span class="muted">({{ $toolCall->status }})</span></p>
                                    @if($toolCall->hasil)
                                        <pre class="mt-2 overflow-x-auto whitespace-pre-wrap text-[11px] text-slate-300">{{ \Illuminate\Support\Str::limit(($toolCall->hasil['output'] ?? json_encode($toolCall->hasil)), 1200) }}</pre>
                                    @endif
                                </div>
                            @endforeach
                        </div>
                    @empty
                        <p class="py-10 text-center text-sm muted">Tulis tujuan pengujian untuk memulai.</p>
                    @endforelse
                    @if($busy)
                        <p class="text-center text-xs muted">Agent sedang memanggil tool…</p>
                    @endif
                </div>

                <form wire:submit="send" class="border-t border-slate-700 p-5">
                    <label for="agent-target" class="block text-[10px] uppercase tracking-widest muted mb-1">Target</label>
                    <select id="agent-target" wire:model="targetId" class="mb-3 w-full rounded-lg bg-slate-900 text-sm">
                        @foreach($targets as $target)
                            <option value="{{ $target->id }}">{{ $target->nama }} — {{ $target->base_url }}</option>
                        @endforeach
                    </select>
                    <label for="agent-prompt" class="sr-only">Pesan untuk agent</label>
                    <textarea id="agent-prompt" wire:model="prompt" rows="2" required maxlength="4000"
                        placeholder="mis. Periksa header keamanan HTTP pada target ini." @disabled($busy)></textarea>
                    <div class="mt-3 flex items-center justify-between gap-4">
                        <p class="text-[10px] muted">Jangan masukkan kredensial. Tool hanya berjalan pada target berizin.</p>
                        <button type="submit" class="btn-primary shrink-0 text-xs" wire:loading.attr="disabled" @disabled($busy)>
                            Kirim<x-jejaksa.icon name="arrow" size="16" />
                        </button>
                    </div>
                </form>
            @endif
        </section>

        <aside aria-labelledby="chat-code-heading" class="panel min-w-0 self-start lg:col-start-2 xl:col-start-auto">
            <div class="panel-heading">
                <h2 id="chat-code-heading" class="text-sm font-semibold">Kode dari Anda</h2>
            </div>
            <div class="space-y-3 p-4">
                @forelse($codeBlocks as $block)
                    <figure class="min-w-0 overflow-hidden rounded-lg border border-slate-700 bg-slate-900/60">
                        <figcaption class="break-words border-b border-slate-700 px-3 py-2 text-xs text-teal-200">{{ $block['language'] }}</figcaption>
                        <pre tabindex="0" class="max-h-80 overflow-auto p-3 text-xs text-slate-200"><code>{{ $block['code'] }}</code></pre>
                    </figure>
                @empty
                    <p class="text-xs muted">Kirim blok kode Markdown dengan tiga backtick untuk menampilkannya di sini.</p>
                @endforelse
            </div>
        </aside>
    </div>
</div>
