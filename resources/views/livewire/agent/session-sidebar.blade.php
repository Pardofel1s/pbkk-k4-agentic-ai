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

<aside class="panel p-3">
    <h2 class="px-3 py-3 text-xs font-semibold muted">SESI SAYA</h2>
    @forelse($sessions as $item)
        <button type="button" wire:click="$dispatch('agent-session-selected', { sessionId: {{ $item->id }} })"
            class="mb-2 block w-full rounded-lg border p-3 text-left {{ $sessionId === $item->id ? 'border-teal-700 bg-teal-950/40' : 'border-transparent hover:border-slate-600' }}">
            <p class="truncate text-sm">{{ $item->judul ?? 'Sesi #'.$item->id }}</p>
            <p class="mt-1 text-[10px] muted">{{ $item->created_at?->diffForHumans() }}</p>
        </button>
    @empty
        <p class="px-3 text-xs muted">Belum ada sesi.</p>
    @endforelse
</aside>
