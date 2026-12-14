<?php

use App\Http\Controllers\ChatSessionController;
use App\Livewire\Actions\Logout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

Route::view('/', 'welcome')->name('home');

Route::post('admin/switch', function (Request $request, Logout $logout): RedirectResponse {
    abort_if($request->user()->can('users.manage'), 403);

    $logout();

    return redirect()->route('filament.admin.auth.login');
})->middleware('auth')->name('admin.switch');

Route::middleware(['auth', 'verified', 'client.area'])->group(function (): void {
    Volt::route('dashboard', 'pages.workspace')->defaults('area', 'dashboard')->name('dashboard');
    Volt::route('targets/create', 'pages.workspace')->defaults('area', 'target-create')->name('targets.create');
    Volt::route('scans/create', 'pages.workspace')->defaults('area', 'scan-create')->name('scans.create');
    foreach (['targets','scans','findings','reports'] as $area) {
        Volt::route($area, 'pages.workspace')->defaults('area', $area)->name($area.'.index');
        Volt::route($area.'/{record}', 'pages.workspace')->defaults('area', $area)->name($area.'.show');
    }
    foreach (['certificates','scan-profiles','tools','vulnerability-types','users'] as $area) {
        Volt::route($area, 'pages.workspace')->defaults('area', $area)->name($area.'.index');
    }
    Volt::route('executions/{record}', 'pages.workspace')->defaults('area', 'executions')->name('executions.show');
    Volt::route('settings', 'pages.workspace')->defaults('area', 'settings')->name('settings');

    // The AI assistant: agent chat on StartAgentTurn + policies. /chat stays as an alias.
    Volt::route('agent', 'agent.chat')->name('agent.chat');
    Route::redirect('chat', '/agent')->name('chat.index');
    Route::redirect('chat/{record}', '/agent');
});

Route::view('profile', 'profile')
    ->middleware(['auth', 'client.area'])
    ->name('profile');

// Authorization pattern for every route: auth + can:<ability>,<route model> (policies in app/Policies).
Route::get('chat-sessions/{chatSession}', [ChatSessionController::class, 'show'])
    ->whereNumber('chatSession')
    ->middleware(['auth', 'can:view,chatSession'])
    ->name('chat-sessions.show');

require __DIR__.'/auth.php';
