<?php

use Livewire\Attributes\Reactive;
use Livewire\Volt\Component;

new class extends Component
{
    #[Reactive]
    public ?int $sessionId = null;

    public function with(): array
    {
        return [
            'sessions' => auth()->user()->chatSessions()->latest('id')->get(),
        ];
    }
}; ?>

<aside class="ai-rail" aria-label="Daftar sesi obrolan">
    <div class="flex items-center justify-between gap-2 border-b border-slate-800/80 px-3 py-3">
        <div class="flex items-center gap-2 min-w-0">
            <span class="flex h-6 w-6 items-center justify-center rounded-md border border-teal-800/70 bg-teal-950 text-teal-300">
                <x-jejaksa.icon name="sparkles" size="14" />
            </span>
            <span class="truncate text-xs font-semibold text-slate-100">Asisten AI</span>
        </div>
        <span class="mono text-[10px] muted">{{ $sessions->count() }}</span>
    </div>

    <div class="flex-1 overflow-y-auto p-2 space-y-1">
        @forelse($sessions as $item)
            <button
                type="button"
                wire:key="agent-session-{{ $item->id }}"
                wire:click="$dispatch('agent-session-selected', { sessionId: {{ $item->id }} })"
                class="ai-rail-item {{ $sessionId === $item->id ? 'is-active' : '' }}"
            >
                <p class="truncate text-xs font-medium text-slate-100">{{ $item->judul ?? 'Sesi #'.$item->id }}</p>
                <div class="mt-1 flex items-center justify-between gap-2 text-[10px] muted mono">
                    <span class="truncate">{{ $item->model_llm ?? config('llm.model') }}</span>
                    <span class="shrink-0">{{ $item->created_at?->diffForHumans(short: true) }}</span>
                </div>
            </button>
        @empty
            <div class="px-3 py-10 text-center text-xs muted">
                Belum ada sesi.
            </div>
        @endforelse
    </div>

    <div class="border-t border-slate-800/80 px-3 py-2.5 text-[10px] muted">
        @if(config('demo.enabled'))
            Mode presentasi · Senopati
        @else
            Terhubung LLM &amp; tool DAST
        @endif
    </div>
</aside>
