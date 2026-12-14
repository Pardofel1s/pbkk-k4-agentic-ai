<?php

use App\Jobs\RunAgentTurn;
use App\Jobs\RunScan;
use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\User;
use App\Services\Agent\AgentLoop;
use App\Services\DesktopNotifier;
use Illuminate\Support\Facades\Http;
use Native\Desktop\Facades\Notification;

function expectDesktopNotification(string $message, bool $fails = false): void
{
    config([
        'nativephp-internal.running' => true,
        'nativephp-internal.api_url' => 'http://desktop.test',
    ]);
    Notification::shouldReceive('title')->once()->with('Jejaksa')->andReturnSelf();
    Notification::shouldReceive('message')->once()->with($message)->andReturnSelf();

    $show = Notification::shouldReceive('show')->once();
    if ($fails) {
        $show->andThrow(new RuntimeException('Native bridge unavailable'));
    }
}

it('skips notifications without an active desktop bridge', function (bool $running, ?string $url) {
    config(['nativephp-internal.api_url' => '']);
    Notification::shouldReceive('title')->never();
    config([
        'nativephp-internal.running' => $running,
        'nativephp-internal.api_url' => $url,
    ]);

    app(DesktopNotifier::class)->notify('Jejaksa', 'Pekerjaan selesai.');
})->with([
    'web with the default NativePHP URL' => [false, 'http://localhost:4000/api/'],
    'desktop without a URL' => [true, null],
    'desktop with an empty URL' => [true, ''],
]);

it('sends a desktop notification and tolerates a delivery error', function (bool $fails) {
    expectDesktopNotification('Pekerjaan selesai.', $fails);

    app(DesktopNotifier::class)->notify('Jejaksa', 'Pekerjaan selesai.');
})->with(['delivered' => false, 'delivery fails' => true]);

it('keeps a finished scan complete regardless of notification delivery', function (bool $fails) {
    Http::preventStrayRequests();
    expectDesktopNotification('Pemindaian selesai.', $fails);

    $client = User::factory()->create()->assignRole('client');
    $target = Target::factory()->for($client)->create([
        'base_url' => 'http://localhost',
        'status_verifikasi' => Target::VERIFIED,
    ]);
    $profile = ScanProfile::factory()->create(['pengaturan' => ['tools' => []]]);
    $scan = Scan::factory()->for($target)->for($profile)->create(['status' => Scan::QUEUED]);

    RunScan::dispatchSync($scan->id, $client->id);

    expect($scan->refresh()->status)->toBe(Scan::COMPLETED)
        ->and($scan->progress)->toBe(100);
})->with(['delivered' => false, 'delivery fails' => true]);

it('notifies when a queued scan is rejected', function () {
    Http::preventStrayRequests();
    expectDesktopNotification('Pemindaian gagal diselesaikan.');

    $client = User::factory()->create()->assignRole('client');
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::REJECTED]);
    $scan = Scan::factory()->for($target)->create(['status' => Scan::QUEUED]);

    RunScan::dispatchSync($scan->id, $client->id);

    expect($scan->refresh()->status)->toBe(Scan::FAILED);
});

it('keeps the assistant reply saved regardless of notification delivery', function (bool $fails) {
    Http::preventStrayRequests();
    expectDesktopNotification('Ada balasan baru dari Asisten AI.', $fails);

    $client = User::factory()->create()->assignRole('client');
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::VERIFIED]);
    $session = ChatSession::factory()->for($client)->create();
    $reply = $session->chatMessages()->make(['role' => 'assistant', 'isi' => 'Contoh balasan.']);
    $this->mock(AgentLoop::class)->shouldReceive('run')->once()->andReturnUsing(function () use ($reply) {
        $reply->save();

        return $reply;
    });

    RunAgentTurn::dispatchSync($session->id, $client->id, $target->id);

    expect($session->chatMessages()->sole()->isi)->toBe('Contoh balasan.');
})->with(['delivered' => false, 'delivery fails' => true]);

it('notifies when an assistant turn fails without including the error', function () {
    Http::preventStrayRequests();
    expectDesktopNotification('Permintaan ke Asisten AI gagal diselesaikan.');

    $client = User::factory()->create()->assignRole('client');
    $target = Target::factory()->for($client)->create(['status_verifikasi' => Target::VERIFIED]);
    $session = ChatSession::factory()->for($client)->create();
    $this->mock(AgentLoop::class)->shouldReceive('run')->once()
        ->andThrow(new RuntimeException('Example internal error'));

    expect(fn () => RunAgentTurn::dispatchSync($session->id, $client->id, $target->id))
        ->toThrow(RuntimeException::class, 'Example internal error');
    expect($session->chatMessages()->sole()->isi)->toContain('gagal');
});
