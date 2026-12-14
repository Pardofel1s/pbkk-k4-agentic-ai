<!DOCTYPE html>
<html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ $title ?? 'Workspace — Jejaksa' }}</title>

        <!-- Fonts -->
        <link rel="icon" href="{{ asset('brand/jejaksa-favicon-32.png') }}">
        <link rel="preload" href="{{ Vite::asset('resources/fonts/plus-jakarta-sans/PlusJakartaSans-Variable.ttf') }}" as="font" type="font/ttf" crossorigin>

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="font-sans antialiased">
        @php
            $isConversationPage = request()->routeIs('agent.chat');
        @endphp
        <a class="skip-link" href="#main-content">Lewati ke konten</a>
        <div class="min-h-screen" x-data="{ navigationOpen: false, isMobile: window.innerWidth < 768 }" @resize.window="isMobile = window.innerWidth < 768" @keydown.escape.window="if(navigationOpen) { navigationOpen = false; $nextTick(() => document.getElementById('open-workspace-navigation')?.focus()); }">
            <livewire:layout.navigation />
            <div class="workspace-body" :inert="isMobile && navigationOpen">
                @if(! $isConversationPage)
                    @php($aiReady = app(\App\Services\Llm\LlmConfig::class)->hasApiKey() || app(\App\Services\Llm\LlmConfig::class)->ollamaEnabled())
                    <header class="topbar">
                        <div class="flex items-center gap-3"><button id="open-workspace-navigation" type="button" class="icon-btn md:hidden" @click="navigationOpen = true; $nextTick(() => document.getElementById('close-workspace-navigation')?.focus())" aria-label="Buka navigasi" :aria-expanded="navigationOpen" aria-controls="workspace-navigation"><x-jejaksa.icon name="menu" /></button><a class="text-sm font-medium text-neutral-200" href="{{ route('dashboard') }}" wire:navigate>Jejaksa</a></div>
                        <div class="flex items-center gap-4"><a href="{{ route('settings') }}" wire:navigate class="hidden items-center gap-2 rounded-full border border-white/[0.08] bg-white/[0.02] px-3 py-1 text-xs text-neutral-300 transition-colors hover:border-white/[0.16] hover:text-white lg:inline-flex"><span class="status-dot {{ $aiReady ? 'bg-teal-400' : 'bg-amber-400' }}"></span><span>{{ $aiReady ? 'AI siap' : 'Atur AI' }}</span></a><span class="h-5 border-l border-neutral-800"></span><a href="{{ route('profile') }}" aria-label="Profil {{ auth()->user()->name }}" wire:navigate><span class="avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 2)) }}</span></a></div>
                    </header>
                @else
                    <header class="topbar md:hidden">
                        <div class="flex items-center gap-3"><button id="open-workspace-navigation" type="button" class="icon-btn" @click="navigationOpen = true; $nextTick(() => document.getElementById('close-workspace-navigation')?.focus())" aria-label="Buka navigasi" :aria-expanded="navigationOpen" aria-controls="workspace-navigation"><x-jejaksa.icon name="menu" /></button><span class="text-sm font-semibold text-neutral-100">Jejaksa</span></div>
                        <a href="{{ route('profile') }}" aria-label="Profil {{ auth()->user()->name }}" wire:navigate><span class="avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name, 0, 2)) }}</span></a>
                    </header>
                @endif
                <main id="main-content" class="{{ $isConversationPage ? 'workspace-main--edge' : 'workspace-main' }}" tabindex="-1">@if(isset($header))<div class="mb-6">{{ $header }}</div>@endif{{ $slot }}</main>
            </div>
        </div>
        @livewireScripts
    </body>
</html>
