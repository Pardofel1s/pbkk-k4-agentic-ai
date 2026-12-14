<?php

use App\Jobs\RunAgentTurn;
use App\Jobs\RunScan;
use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\ScanProfile;
use App\Models\Target;
use App\Models\User;
use App\Providers\NativeAppServiceProvider;
use App\Services\Agent\AgentLoop;
use App\Services\DesktopNotifier;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Native\Desktop\Events\Menu\MenuItemClicked;
use Native\Desktop\Facades\Notification;

it('boots the main window and sends a Windows-safe tray menu', function () {
    config(['nativephp-internal.api_url' => 'http://desktop.test']);
    Http::preventStrayRequests();
    Http::fake(['http://desktop.test/*' => Http::response()]);
    Artisan::shouldReceive('call')->once()->with('db:seed', Mockery::type('array'));

    app(NativeAppServiceProvider::class)->boot();

    $tray = Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/menu-bar/create'))
        ->sole()[0]->data();

    expect($tray['onlyShowContextMenu'])->toBeTrue()
        ->and($tray['showDockIcon'])->toBeTrue()
        ->and(array_slice(array_column($tray['contextMenu'], 'id'), 0, 3))
        ->toBe(['jejaksa-tray-client', 'jejaksa-tray-agent', 'jejaksa-tray-admin'])
        ->and(array_column($tray['contextMenu'], 'event'))->toBe(array_fill(0, 3, MenuItemClicked::class));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/window/open')
        && $request['id'] === 'main'
        && $request['url'] === route('dashboard'));
});

it('opens or focuses the main window at the selected tray route', function (string $id, string $route, bool $alreadyOpen) {
    config([
        'nativephp-internal.running' => true,
        'nativephp-internal.api_url' => 'http://desktop.test',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'http://desktop.test/window/all' => Http::response($alreadyOpen ? [['id' => 'main']] : []),
        'http://desktop.test/window/open' => Http::response(),
        'http://desktop.test/window/url' => Http::response(),
    ]);

    MenuItemClicked::dispatch(['id' => $id]);

    $requests = Http::recorded()->map(fn (array $pair) => $pair[0]);
    expect($requests->map(fn (Request $request) => parse_url($request->url(), PHP_URL_PATH))->all())
        ->toBe($alreadyOpen ? ['/window/all', '/window/open', '/window/url'] : ['/window/all', '/window/open'])
        ->and($requests[1]['id'])->toBe('main')
        ->and($requests[1]['url'])->toBe(route($route));

    if ($alreadyOpen) {
        expect($requests[2]->data())->toBe(['id' => 'main', 'url' => route($route)]);
    }
})->with([
    'Client portal' => ['jejaksa-tray-client', 'dashboard'],
    'AI assistant' => ['jejaksa-tray-agent', 'agent.chat'],
    'Admin login' => ['jejaksa-tray-admin', 'filament.admin.auth.login'],
])->with(['existing window' => true, 'closed window' => false]);

it('ignores clicks outside the tray navigation', function () {
    config([
        'nativephp-internal.running' => true,
        'nativephp-internal.api_url' => 'http://desktop.test',
    ]);
    Http::fake();

    MenuItemClicked::dispatch(['id' => 'other-menu-item', 'url' => 'http://desktop.test/other']);

    Http::assertNothingSent();
});

function expectDesktopNotification(string $message, bool $fails = false): void
{
    config([
        'nativephp-internal.running' => true,
        'nativephp-internal.api_url' => 'http://desktop.test',
    ]);
    Notification::shouldReceive('title')->once()->with('Jejaksa')->andReturnSelf();
    Notification::shouldReceive('message')->once()->with($message)->andReturnSelf();
    Notification::shouldReceive('reference')->once()->with(Mockery::on(Str::isUuid(...)))->andReturnSelf();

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

it('uses different references for successive notifications in the same process', function () {
    config([
        'nativephp-internal.running' => true,
        'nativephp-internal.api_url' => 'http://desktop.test',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'http://desktop.test/notification' => fn (Request $request) => Http::response([
            'reference' => $request['reference'] ?? 'bridge-reference',
        ]),
    ]);

    $notifier = app(DesktopNotifier::class);
    $notifier->notify('Jejaksa', 'Pekerjaan pertama selesai.');
    $notifier->notify('Jejaksa', 'Pekerjaan kedua selesai.');

    [$first, $second] = Http::recorded()->map(fn (array $pair) => $pair[0]['reference'])->all();

    Http::assertSentCount(2);
    expect(Str::isUuid($first))->toBeTrue()
        ->and(Str::isUuid($second))->toBeTrue()
        ->and($second)->not->toBe($first);
});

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
