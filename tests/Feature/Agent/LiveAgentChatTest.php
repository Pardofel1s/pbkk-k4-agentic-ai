<?php

use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\Target;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;

function agentClient(): User
{
    return User::factory()->create()->assignRole('client');
}

function demoTarget(?User $owner = null): Target
{
    return Target::factory()->for($owner ?? User::factory())->create([
        'base_url' => 'http://localhost:8000',
        'status_verifikasi' => Target::VERIFIED,
    ]);
}

/**
 * LLM answers with one tool call, then (after seeing the tool result) a final text answer.
 */
function fakeAgentConversation(): void
{
    Http::fake([
        '*/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => [[
                    'id' => 'call_1',
                    'type' => 'function',
                    'function' => ['name' => 'check_security_headers', 'arguments' => '{"url":"http://localhost:8000"}'],
                ]],
            ]]]])
            ->push(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => 'Target tidak mengirim header Content-Security-Policy.',
            ]]]]),
        'localhost:8000*' => Http::response('ok', 200, ['X-Frame-Options' => 'DENY']),
    ]);
}

it('proposes a plan first and runs tools via StartScan only after the client approves', function () {
    $user = agentClient();
    $target = demoTarget($user);
    fakeAgentConversation();

    $this->actingAs($user);

    $component = Volt::test('agent.chat')
        ->call('startSession')
        ->set('targetId', $target->id)
        ->set('prompt', 'Periksa header keamanan target.')
        ->call('send');

    $session = ChatSession::query()->firstWhere('user_id', $user->id);

    // Before approval: zero tools and zero scans have executed.
    expect($session->target_id)->toBe($target->id)
        ->and($session->hasPendingPlan())->toBeTrue()
        ->and($session->scans()->count())->toBe(0)
        ->and($session->chatMessages()->whereHas('toolCalls')->exists())->toBeFalse();

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'localhost:8000'));

    // Client approves the plan: StartScan runs, tool executes, findings & summary appear.
    $component
        ->assertSet('prompt', '')
        ->assertSee('Setujui & Jalankan')
        ->call('approvePlan');

    $session->refresh();

    expect($session->hasPendingPlan())->toBeFalse()
        ->and($session->scans()->count())->toBe(1)
        ->and($session->chatMessages()->where('role', 'user')->count())->toBe(1)
        ->and($session->chatMessages()->where('role', 'assistant')->where('isi', 'like', '%Content-Security-Policy%')->exists())->toBeTrue()
        ->and($session->chatMessages()->whereHas('toolCalls')->exists())->toBeTrue()
        ->and($session->chatMessages()->where('isi', '')->exists())->toBeFalse()
        ->and(App\Models\ToolCall::query()->count())->toBe(1);

    // The approved step ran once, in RunScan; the summary turn did not call the tool again.
    Http::assertSentCount(3);
});

it('renders agent markdown but strips raw html from the llm', function () {
    $user = agentClient();
    demoTarget($user);
    $session = $user->chatSessions()->create(['model_llm' => 'qwen3:14b']);
    $session->chatMessages()->create([
        'role' => 'assistant',
        'isi' => "**Temuan:**\n\n- CSP hilang\n\n<script>alert(1)</script>[x](javascript:alert(1))",
    ]);

    $this->actingAs($user);

    Volt::test('agent.chat')
        ->assertSeeHtml('<strong>Temuan:</strong>')
        ->assertSeeHtml('<li>CSP hilang</li>')
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->assertDontSeeHtml('javascript:alert(1)');
});

it('is reachable only by users who may chat', function () {
    demoTarget();

    $this->actingAs(agentClient());
    Volt::test('agent.chat')->call('startSession')->assertOk();

    $this->actingAs(User::query()->firstWhere('email', config('auth.admin.email')));
    Volt::test('agent.chat')->call('startSession')->assertForbidden();
});

it('switches the chat to the selected session from the sidebar event', function () {
    $user = agentClient();
    $first = $user->chatSessions()->create(['model_llm' => 'qwen3:14b']);
    $first->chatMessages()->create(['role' => 'user', 'isi' => 'Prompt sesi pertama']);
    $first->chatMessages()->create(['role' => 'assistant', 'isi' => 'Jawaban sesi pertama']);
    $latest = $user->chatSessions()->create(['model_llm' => 'qwen3:14b']);
    $latest->chatMessages()->create(['role' => 'assistant', 'isi' => 'Jawaban sesi terbaru']);

    $this->actingAs($user);

    Volt::test('agent.chat')
        ->assertSee('Jawaban sesi terbaru')
        ->dispatch('agent-session-selected', sessionId: $first->id)
        ->assertSet('sessionId', $first->id)
        ->assertSeeInOrder(['Prompt sesi pertama', 'Jawaban sesi pertama'])
        ->assertDontSee('Jawaban sesi terbaru');
});

it('rejects another user session id from the sidebar event', function () {
    $otherSession = agentClient()->chatSessions()->create(['model_llm' => 'qwen3:14b']);

    $this->actingAs(agentClient());

    Volt::test('agent.chat')
        ->dispatch('agent-session-selected', sessionId: $otherSession->id)
        ->assertNotFound();
});

it('lists only owned targets and rejects a foreign target even if sent directly', function () {
    $client = agentClient();
    $own = demoTarget($client);
    $foreign = demoTarget();
    $foreign->update(['nama' => 'Target milik akun lain']);
    $this->actingAs($client);
    Http::fake();

    Volt::test('agent.chat')
        ->assertSet('targetId', $own->id)
        ->assertDontSee($foreign->nama)
        ->call('startSession')
        ->set('targetId', $foreign->id)
        ->set('prompt', 'Cek header')
        ->call('send')->assertForbidden();

    Http::assertNothingSent();
});

it('shows user code as text in the code panel for the selected session', function () {
    $user = agentClient();
    $plain = $user->chatSessions()->create(['model_llm' => 'qwen3:14b']);
    $code = $user->chatSessions()->create(['model_llm' => 'qwen3:14b']);
    $code->chatMessages()->create([
        'role' => 'user',
        'isi' => "Contoh:\n```html\n<p>Halo</p>\n```\n~~~text\nBaris kedua\n~~~",
    ]);
    $code->chatMessages()->create([
        'role' => 'assistant',
        'isi' => "```php\necho 'contoh';\n```",
    ]);

    $this->actingAs($user);

    Volt::test('agent.chat')
        ->assertSee('Kode dari Anda')
        ->assertSeeHtml('<code>&lt;p&gt;Halo&lt;/p&gt;')
        ->assertSeeHtml('<code>Baris kedua')
        ->assertDontSeeHtml("<code>echo 'contoh';")
        ->dispatch('agent-session-selected', sessionId: $plain->id)
        ->assertDontSeeHtml('<code>&lt;p&gt;Halo&lt;/p&gt;');
});

it('shows a clear message instead of 404 when /agent is used without any verified target', function () {
    $client = agentClient();
    Http::fake();
    $this->actingAs($client);

    $this->get('/agent')
        ->assertOk()
        ->assertSee('Belum ada target terverifikasi');

    Volt::test('agent.chat')
        ->call('startSession')
        ->set('prompt', 'Cek header keamanan')
        ->call('send')
        ->assertHasErrors(['targetId']);

    Http::assertNothingSent();
});

it('shows Progres, Temuan, Laporan tabs and Scan cepat link in one screen', function () {
    $client = agentClient();
    $target = demoTarget($client);
    $session = $client->chatSessions()->create(['target_id' => $target->id, 'model_llm' => 'qwen3:14b']);
    $scan = \App\Models\Scan::factory()->for($target)->create([
        'status' => \App\Models\Scan::COMPLETED,
        'progress' => 100,
    ]);
    \App\Models\Scan::query()->whereKey($scan->id)->update(['chat_session_id' => $session->id]);
    $finding = \App\Models\Finding::factory()->for($scan)->create([
        'url_terdampak' => 'http://localhost:8000/login',
        'proof' => 'Header CSP tidak ditemukan.',
    ]);

    $this->actingAs($client);

    $this->get('/agent')
        ->assertOk()
        ->assertSee('Scan cepat')
        ->assertSee(route('scans.create'), false);

    Volt::test('agent.chat')
        ->call('switchTab', 'progress')
        ->assertSee("Scan #{$scan->id}")
        ->call('switchTab', 'findings')
        ->assertSee('http://localhost:8000/login')
        ->assertSee('Header CSP tidak ditemukan.')
        ->call('generateSessionReport', $scan->id)
        ->assertSet('activeTab', 'reports')
        ->assertSee("Laporan v1 · Scan #{$scan->id}");
});

it('runs SessionPlanner via /plan slash command, filters tools, and updates Dual-Graph after approval', function () {
    $client = agentClient();
    $target = demoTarget($client);

    Http::fake([
        '*/chat/completions' => Http::sequence()
            ->push(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => json_encode([
                    'reasoning' => 'Audit header HTTP dan cookie sesi terlebih dahulu.',
                    'steps' => [
                        [
                            'title' => 'Audit header keamanan HTTP',
                            'pillar' => 'Config',
                            'tool_name' => 'check_security_headers',
                            'target_url' => 'http://localhost:8000',
                            'arguments' => ['url' => 'http://localhost:8000'],
                            'priority' => 95,
                            'rationale' => 'Memeriksa CSP dan HSTS.',
                        ],
                        [
                            'title' => 'Tool tidak terdaftar harus dibuang',
                            'pillar' => 'Runtime',
                            'tool_name' => 'sqlmap',
                            'target_url' => 'http://localhost:8000',
                            'arguments' => ['url' => 'http://localhost:8000'],
                            'priority' => 90,
                        ],
                        [
                            'title' => 'Endpoint transfer harus diblokir deny-path',
                            'pillar' => 'Runtime',
                            'tool_name' => 'check_csrf_token',
                            'target_url' => 'http://localhost:8000/transfer/send',
                            'arguments' => ['url' => 'http://localhost:8000/transfer/send'],
                            'priority' => 80,
                        ],
                    ],
                ]),
            ]]]])
            ->push(['choices' => [['message' => [
                'role' => 'assistant',
                'content' => 'Ringkasan selesai: CSP belum terpasang.',
            ]]]]),
        'localhost:8000*' => Http::response('<html>ok</html>', 200, [
            'X-Frame-Options' => 'DENY',
            'Set-Cookie' => 'jejaksa_sid=abc; Path=/',
        ]),
    ]);

    $this->actingAs($client);

    $component = Volt::test('agent.chat')
        ->call('startSession')
        ->set('targetId', $target->id)
        ->set('prompt', '/plan Audit keamanan permukaan target')
        ->call('send');

    $session = ChatSession::query()->firstWhere('user_id', $client->id);

    expect($session->hasPendingPlan())->toBeTrue()
        ->and($session->pending_plan['mode'])->toBe('planner')
        ->and(collect($session->pending_plan['steps'])->pluck('tool_name')->all())
        ->toBe(['check_security_headers', 'check_csrf_token'])
        ->and($session->pending_plan['steps'][1]['denied_by_path'])->toBe('/transfer')
        ->and($session->scans()->count())->toBe(0);

    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'localhost:8000'));

    $component
        ->assertSee('Audit header keamanan HTTP')
        ->assertSee('Diblokir deny-path /transfer')
        ->call('approvePlan')
        ->set('prompt', '/graf')
        ->call('send')
        ->assertSet('graphOpen', true)
        ->assertSee('Dual-Graph')
        ->assertSee('http://localhost:8000')
        ->assertSee('check_security_headers');

    expect($session->fresh()->scans()->count())->toBe(1);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/transfer'));
});

it('updates session deny-paths via /deny slash command without calling the LLM', function () {
    $client = agentClient();
    demoTarget($client);
    Http::fake();
    $this->actingAs($client);

    Volt::test('agent.chat')
        ->call('startSession')
        ->set('prompt', '/deny /logout, /admin, /billing')
        ->call('send')
        ->assertSet('prompt', '')
        ->assertSee('/admin');

    $session = ChatSession::query()->firstWhere('user_id', $client->id);

    expect($session->activeDenyPaths())->toBe(['/logout', '/admin', '/billing']);
    Http::assertNothingSent();
});

it('cancels only active scans of the session and never overwrites a finished one', function () {
    $user = agentClient();
    $target = demoTarget($user);
    $session = ChatSession::factory()->for($user)->create(['target_id' => $target->id]);
    $running = Scan::factory()->for($target)->create(['status' => Scan::RUNNING]);
    $completed = Scan::factory()->for($target)->create(['status' => Scan::COMPLETED]);
    Scan::query()->whereKey([$running->id, $completed->id])->update(['chat_session_id' => $session->id]);

    $this->actingAs($user);
    $chat = Volt::test('agent.chat')->call('selectSession', $session->id);

    $chat->call('cancelScan', $completed->id)->assertSet('notice', "Scan #{$completed->id} sudah selesai, jadi tidak dibatalkan.");
    $chat->call('cancelScan', $running->id)->assertSet('notice', "Scan #{$running->id} dibatalkan.");

    expect($completed->fresh()->status)->toBe(Scan::COMPLETED)
        ->and($running->fresh()->status)->toBe(Scan::CANCELLED);
});

it('runs two approved steps of one tool on their own URLs and shows each URL in Progres', function () {
    $user = agentClient();
    $target = demoTarget($user);
    $step = fn (string $id, string $path): array => ['id' => $id, 'tool_name' => 'check_security_headers', 'arguments' => ['url' => "http://localhost:8000{$path}"], 'url' => "http://localhost:8000{$path}", 'registered' => true, 'denied_by_path' => null, 'approved' => true];
    $session = ChatSession::factory()->for($user)->create(['target_id' => $target->id, 'pending_plan' => [
        'status' => 'awaiting_approval',
        'steps' => [$step('call_login', '/login'), $step('call_admin', '/admin')],
    ]]);
    $session->chatMessages()->create(['role' => 'user', 'isi' => 'Cek header /login dan /admin']);
    Http::fake([
        '*/chat/completions' => Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => 'Login tanpa CSP, admin tanpa HSTS.']]]]),
        'localhost:8000/login' => Http::response('ok', 200, ['Strict-Transport-Security' => 'max-age=1']),
        'localhost:8000/admin' => Http::response('ok', 200, ['Content-Security-Policy' => "default-src 'self'"]),
    ]);

    $this->actingAs($user);
    $chat = Volt::test('agent.chat')->call('selectSession', $session->id)->call('approvePlan');

    $scan = $session->scans()->sole();
    expect($scan->status)->toBe(Scan::COMPLETED)
        ->and($scan->toolCalls()->pluck('parameter')->all())->toBe([['url' => 'http://localhost:8000/login'], ['url' => 'http://localhost:8000/admin']]);
    // One request per step, plus the summary; each URL exactly once.
    Http::assertSentCount(3);
    foreach (['/login', '/admin'] as $path) {
        Http::assertSent(fn ($request): bool => $request->url() === "http://localhost:8000{$path}");
    }

    // The summary got each step's own result, not "not run by the scan".
    $summaryRequest = collect(Http::recorded())->map(fn ($pair) => $pair[0])->first(fn ($request): bool => str_contains($request->url(), 'chat/completions'));
    $toolMessages = collect($summaryRequest->data()['messages'])->where('role', 'tool')->pluck('content', 'tool_call_id');
    expect($toolMessages['call_login'])->toContain('Strict-Transport-Security: max-age=1')
        ->and($toolMessages['call_admin'])->toContain('Content-Security-Policy:')
        ->and($toolMessages->implode(' '))->not->toContain('tidak dijalankan oleh scan');

    $chat->call('switchTab', 'progress')->assertSee('http://localhost:8000/login')->assertSee('http://localhost:8000/admin');
});
