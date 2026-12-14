<?php

use App\Models\AllowedHost;
use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\Target;
use App\Models\Tool as ToolRecord;
use App\Models\ToolCall as ToolCallRecord;
use App\Models\User;
use App\Services\Agent\AgentLoop;
use App\Tools\ToolContext;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * An OpenAI chat completion that answers with plain text.
 *
 * @return array<string, mixed>
 */
function llmTextReply(string $text): array
{
    return ['choices' => [['message' => ['role' => 'assistant', 'content' => $text]]]];
}

/**
 * An OpenAI chat completion that asks for one tool call.
 *
 * @param  array<string, mixed>  $arguments
 * @return array<string, mixed>
 */
function llmToolCallReply(string $name, array $arguments, string $id = 'call_1'): array
{
    return ['choices' => [['message' => [
        'role' => 'assistant',
        'content' => null,
        'tool_calls' => [[
            'id' => $id,
            'type' => 'function',
            'function' => ['name' => $name, 'arguments' => json_encode($arguments)],
        ]],
    ]]]];
}

/**
 * The `tool` message the agent sent back to the LLM for a call id, if any.
 *
 * @return array<string, mixed>|null
 */
function sentToolMessage(string $callId): ?array
{
    foreach (Http::recorded() as [$request]) {
        foreach ($request->data()['messages'] ?? [] as $message) {
            if (($message['role'] ?? null) === 'tool' && $message['tool_call_id'] === $callId) {
                return $message;
            }
        }
    }

    return null;
}

beforeEach(function () {
    config()->set('llm.base_url', 'https://llm.test/v1');
    config()->set('llm.api_key', null);
    AllowedHost::factory()->create(['host' => 'example.test']);
    AllowedHost::factory()->create(['host' => 'other.test']);

    $this->client = User::factory()->create()->assignRole('client');
    $this->target = Target::factory()->for($this->client)->create(['base_url' => 'https://example.test', 'status_verifikasi' => Target::VERIFIED]);
    $this->session = ChatSession::factory()->for($this->client)->create();
    $this->session->chatMessages()->create(['role' => 'user', 'isi' => 'Cek header keamanan example.test']);
    $this->context = new ToolContext($this->client, $this->target);
    $this->loop = app(AgentLoop::class);
});

it('saves a plain answer and runs no tools', function () {
    Http::fake(['llm.test/*' => Http::response(llmTextReply('Halo, mau cek apa?'))]);

    $reply = $this->loop->run($this->session, $this->context);

    expect($reply->role)->toBe('assistant')
        ->and($reply->isi)->toBe('Halo, mau cek apa?')
        ->and(ToolCallRecord::query()->count())->toBe(0);

    Http::assertSent(function (Request $request) {
        $messages = $request->data()['messages'];

        return $messages[0]['role'] === 'system'
            && str_contains($messages[0]['content'], 'https://example.test')
            && $messages[1] === ['role' => 'user', 'content' => 'Cek header keamanan example.test'];
    });
});

it('runs the requested tool, logs it and sends the result back to the LLM', function () {
    $scan = Scan::factory()->for($this->target)->create();

    Http::fake([
        'llm.test/*' => Http::sequence()
            ->push(llmToolCallReply('check_security_headers', ['url' => 'https://example.test'], 'call_7'))
            ->push(llmTextReply('CSP belum dipasang.')),
        'example.test*' => Http::response('ok', 200, ['X-Frame-Options' => 'DENY']),
    ]);

    $reply = $this->loop->run($this->session, new ToolContext($this->client, $this->target, $scan));

    expect($reply->isi)->toBe('CSP belum dipasang.')
        ->and($this->session->chatMessages()->pluck('role')->all())->toBe(['user', 'assistant', 'assistant']);

    $log = ToolCallRecord::query()->sole();

    expect($log->status)->toBe('success')
        ->and($log->tool->nama)->toBe('check_security_headers')
        ->and($log->parameter)->toBe(['url' => 'https://example.test'])
        ->and($log->hasil['output'])->toContain('X-Frame-Options: DENY')
        ->and($log->scan_id)->toBe($scan->id)
        ->and($log->loggable->is($this->target))->toBeTrue()
        ->and($log->chatMessage->role)->toBe('assistant');

    expect(sentToolMessage('call_7')['content'])->toContain('X-Frame-Options: DENY');
});

it('creates the tools row from the registered tool on first use', function () {
    Http::fake([
        'llm.test/*' => Http::sequence()
            ->push(llmToolCallReply('check_security_headers', ['url' => 'https://example.test']))
            ->push(llmTextReply('Selesai.')),
        'example.test*' => Http::response('ok'),
    ]);

    $this->loop->run($this->session, $this->context);

    expect(ToolRecord::query()->sole())
        ->nama->toBe('check_security_headers')
        ->status->toBeTrue();
});

it('blocks and logs a tool call outside the target scope', function () {
    Http::fake([
        'llm.test/*' => Http::sequence()
            ->push(llmToolCallReply('check_security_headers', ['url' => 'https://other.test']))
            ->push(llmTextReply('Host itu di luar scope.')),
        '*' => Http::response('should not be requested'),
    ]);

    $this->loop->run($this->session, $this->context);

    expect(ToolCallRecord::query()->sole())
        ->status->toBe('failed')
        ->error_msg->toContain('outside the scope');

    expect(sentToolMessage('call_1')['content'])->toStartWith('Error: invalid arguments.');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'other.test'));
});

it('answers an unknown tool with an error and keeps going', function () {
    Http::fake(['llm.test/*' => Http::sequence()
        ->push(llmToolCallReply('rm_rf', ['path' => '/']))
        ->push(llmTextReply('Tool itu tidak ada.')),
    ]);

    $reply = $this->loop->run($this->session, $this->context);

    expect($reply->isi)->toBe('Tool itu tidak ada.')
        ->and(ToolCallRecord::query()->count())->toBe(0)
        ->and(sentToolMessage('call_1')['content'])->toBe('Error: unknown tool [rm_rf].');
});

it('refuses a tool that is disabled in the tools table', function () {
    ToolRecord::query()->create(['nama' => 'check_security_headers', 'deskripsi' => 'x', 'status' => false]);

    Http::fake([
        'llm.test/*' => Http::sequence()
            ->push(llmToolCallReply('check_security_headers', ['url' => 'https://example.test']))
            ->push(llmTextReply('Tool dimatikan.')),
        'example.test*' => Http::response('ok'),
    ]);

    $this->loop->run($this->session, $this->context);

    expect(ToolCallRecord::query()->sole())
        ->status->toBe('failed')
        ->error_msg->toBe('Tool is disabled.');

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'example.test'));
});

it('stops after the configured number of steps', function () {
    config()->set('llm.max_steps', 2);

    Http::fake([
        'llm.test/*' => Http::response(llmToolCallReply('check_security_headers', ['url' => 'https://example.test'])),
        'example.test*' => Http::response('ok'),
    ]);

    $reply = $this->loop->run($this->session, $this->context);

    expect($reply->isi)->toContain('Batas 2 langkah')
        ->and(ToolCallRecord::query()->count())->toBe(2);
});

it('does not start an LLM call when the turn budget cannot fit one', function () {
    config()->set('llm.turn_timeout', 60);
    config()->set('llm.timeout', 120);
    Http::fake();

    $reply = $this->loop->run($this->session, $this->context);

    expect($reply->isi)->toContain('Batas waktu 60 detik');

    Http::assertNothingSent();
});

it('reserves enough time for Ollama and its Senopati fallback', function () {
    config()->set('llm.turn_timeout', 150);
    config()->set('llm.timeout', 120);
    config()->set('llm.ollama.enabled', true);
    config()->set('llm.ollama.timeout', 60);
    Http::fake();

    $reply = $this->loop->run($this->session, $this->context);

    expect($reply->isi)->toContain('Batas waktu 150 detik');
    Http::assertNothingSent();
});

it('skips tools and stops when the turn runs out of time', function () {
    config()->set('llm.turn_timeout', 300);
    config()->set('llm.timeout', 120);

    Http::fake([
        'llm.test/*' => function () {
            $this->travel(250)->seconds();

            return Http::response(llmToolCallReply('check_security_headers', ['url' => 'https://example.test']));
        },
        'example.test*' => Http::response('ok'),
    ]);

    $reply = $this->loop->run($this->session, $this->context);

    expect($reply->isi)->toContain('Batas waktu 300 detik')
        ->and(ToolCallRecord::query()->count())->toBe(0);

    Http::assertSentCount(1);
});

it('proposes a plan without running any tool until approved when requireApproval is true', function () {
    Http::fake([
        'llm.test/*' => Http::response(llmToolCallReply('check_security_headers', ['url' => 'https://example.test'], 'call_plan_1')),
        'example.test*' => Http::response('should never be requested yet'),
    ]);

    $reply = $this->loop->run($this->session, $this->context, requireApproval: true);

    $this->session->refresh();

    expect($reply->isi)->toContain('menunggu persetujuan')
        ->and($reply->isi)->toContain('check_security_headers')
        ->and($this->session->hasPendingPlan())->toBeTrue()
        ->and($this->session->pending_plan['steps'][0]['tool_name'])->toBe('check_security_headers')
        ->and(ToolCallRecord::query()->count())->toBe(0);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'example.test'));
});

it('blocks session deny_paths during approved plan execution without touching the network', function () {
    $this->session->update([
        'target_id' => $this->target->id,
        'deny_paths' => ['/logout', '/transfer'],
        'pending_plan' => [
            'status' => 'approved',
            'assistant_message' => llmToolCallReply('check_csrf_token', ['url' => 'https://example.test/transfer/confirm'], 'call_deny')['choices'][0]['message'],
            'steps' => [[
                'id' => 'call_deny',
                'tool_name' => 'check_csrf_token',
                'arguments' => ['url' => 'https://example.test/transfer/confirm'],
                'url' => 'https://example.test/transfer/confirm',
                'registered' => true,
                'denied_by_path' => '/transfer',
                'approved' => true,
            ]],
        ],
    ]);

    Http::fake([
        'llm.test/*' => Http::response(llmTextReply('Path /transfer diblokir oleh deny-path.')),
        'example.test*' => Http::response('should not be called'),
    ]);

    $reply = $this->loop->runApprovedPlan($this->session, $this->context);

    expect($reply->isi)->toContain('diblokir')
        ->and($this->session->fresh()->pending_plan)->toBeNull()
        ->and(sentToolMessage('call_deny')['content'])->toContain('deny-path')
        ->and(ToolCallRecord::query()->count())->toBe(0);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'example.test'));
});

it('does not save a plan or execute any tool when the client cancels while AI is planning', function () {
    $scan = Scan::factory()->for($this->target)->create(['status' => Scan::RUNNING]);
    Scan::query()->whereKey($scan->id)->update(['chat_session_id' => $this->session->id]);

    Http::fake([
        'llm.test/*' => function () {
            app(\App\Services\Agent\StartAgentTurn::class)->cancel($this->client, $this->session);

            return Http::response(llmToolCallReply('check_security_headers', ['url' => 'https://example.test'], 'call_cancel'));
        },
        'example.test*' => Http::response('should never run'),
    ]);

    $reply = $this->loop->run($this->session, new ToolContext($this->client, $this->target, $scan), requireApproval: true);

    expect($reply->isi)->toContain('dibatalkan')
        ->and($this->session->fresh()->hasPendingPlan())->toBeFalse()
        ->and($scan->fresh()->status)->toBe(Scan::CANCELLED)
        ->and(ToolCallRecord::query()->count())->toBe(0);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'example.test'));
});

/**
 * Store an approved two-step plan on the session and return a running scan linked to it.
 */
function approvedPlanScan(ChatSession $session, Target $target): Scan
{
    $steps = [];
    foreach (['call_a', 'call_b'] as $id) {
        $steps[] = ['id' => $id, 'tool_name' => 'check_security_headers', 'arguments' => ['url' => 'https://example.test/'.$id], 'url' => 'https://example.test/'.$id, 'registered' => true, 'denied_by_path' => null, 'approved' => true];
    }
    $session->update(['target_id' => $target->id, 'pending_plan' => ['status' => 'awaiting_approval', 'steps' => $steps]]);

    $scan = Scan::factory()->for($target)->create(['status' => Scan::RUNNING]);
    Scan::query()->whereKey($scan->id)->update(['chat_session_id' => $session->id]);

    return $scan;
}

it('stops when the backing scan is cancelled from the scan list while the AI is planning', function () {
    $scan = Scan::factory()->for($this->target)->create(['status' => Scan::RUNNING]);

    Http::fake([
        'llm.test/*' => function () use ($scan) {
            // Only the scan row changes, as the scan list's Batalkan button does; no cache flag.
            Scan::query()->whereKey($scan->id)->update(['status' => Scan::CANCELLED]);

            return Http::response(llmToolCallReply('check_security_headers', ['url' => 'https://example.test'], 'call_plan'));
        },
        'example.test*' => Http::response('should never run'),
    ]);

    $reply = $this->loop->run($this->session, new ToolContext($this->client, $this->target, $scan), requireApproval: true);

    expect($reply->isi)->toContain('dibatalkan')
        ->and($this->session->fresh()->hasPendingPlan())->toBeFalse()
        ->and(ToolCallRecord::query()->count())->toBe(0);
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'example.test'));
});

it('runs nothing when the scan was cancelled while the approved plan waited in the queue', function () {
    $scan = approvedPlanScan($this->session, $this->target);
    Scan::query()->whereKey($scan->id)->update(['status' => Scan::CANCELLED]);
    Http::fake(['*' => Http::response('should never be called')]);
    $before = $this->session->chatMessages()->count();

    $reply = $this->loop->runApprovedPlan($this->session->fresh(), new ToolContext($this->client, $this->target, $scan));

    expect($reply->isi)->toContain('dibatalkan')
        ->and($this->session->chatMessages()->count())->toBe($before + 1)
        ->and($this->session->fresh()->hasPendingPlan())->toBeFalse()
        ->and(ToolCallRecord::query()->count())->toBe(0);
    Http::assertNothingSent();
});

/**
 * Log a finished tool call of the scan, as RunScan does.
 */
function scanToolResult(Scan $scan, Target $target, string $output): ToolCallRecord
{
    $tool = ToolRecord::query()->firstOrCreate(['nama' => 'check_security_headers'], ['deskripsi' => 'x', 'status' => true]);

    return ToolCallRecord::query()->create([
        'scan_id' => $scan->id, 'tool_id' => $tool->id, 'loggable_type' => $target->getMorphClass(), 'loggable_id' => $target->id,
        'parameter' => ['url' => $target->base_url], 'hasil' => ['output' => $output], 'status' => 'success',
    ]);
}

it('summarises the approved plan from the scan results without calling any tool again', function () {
    $scan = approvedPlanScan($this->session, $this->target);
    $first = scanToolResult($scan, $this->target, 'Missing: Content-Security-Policy');
    $second = scanToolResult($scan, $this->target, 'Missing: Strict-Transport-Security');
    Scan::query()->whereKey($scan->id)->update(['status' => Scan::COMPLETED]);
    Http::fake([
        'llm.test/*' => Http::response(llmTextReply('CSP dan HSTS tidak dikirim.')),
        'example.test*' => Http::response('should never run'),
    ]);

    $reply = $this->loop->runApprovedPlan($this->session->fresh(), new ToolContext($this->client, $this->target, $scan->fresh()));

    expect($reply->isi)->toBe('CSP dan HSTS tidak dikirim.')
        ->and(ToolCallRecord::query()->count())->toBe(2)
        ->and($first->fresh()->chat_message_id)->toBe($reply->id)
        ->and($second->fresh()->chat_message_id)->toBe($reply->id)
        ->and($this->session->chatMessages()->where('isi', '')->exists())->toBeFalse()
        ->and($this->session->fresh()->hasPendingPlan())->toBeFalse();
    expect(sentToolMessage('call_a')['content'])->toContain('Content-Security-Policy')
        ->and(sentToolMessage('call_b')['content'])->toContain('Strict-Transport-Security');
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'example.test'));
});

it('reports steps without a scan result as not run, and still calls no tool', function () {
    $scan = approvedPlanScan($this->session, $this->target);
    Scan::query()->whereKey($scan->id)->update(['status' => Scan::FAILED]);
    Http::fake([
        'llm.test/*' => Http::response(llmTextReply('Scan gagal, belum ada bukti.')),
        'example.test*' => Http::response('should never run'),
    ]);

    $reply = $this->loop->runApprovedPlan($this->session->fresh(), new ToolContext($this->client, $this->target, $scan->fresh()));

    expect($reply->isi)->toBe('Scan gagal, belum ada bukti.')
        ->and(ToolCallRecord::query()->count())->toBe(0)
        ->and($this->session->chatMessages()->where('isi', '')->exists())->toBeFalse()
        ->and(sentToolMessage('call_a')['content'])->toContain('tidak dijalankan oleh scan');
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'example.test'));
});

it('saves no summary and no blank message when the scan is cancelled while the AI summarises', function () {
    $scan = approvedPlanScan($this->session, $this->target);
    scanToolResult($scan, $this->target, 'Missing: Content-Security-Policy');
    Http::fake([
        'llm.test/*' => function () use ($scan) {
            Scan::query()->whereKey($scan->id)->update(['status' => Scan::CANCELLED]);

            return Http::response(llmTextReply('ringkasan yang tidak boleh tersimpan'));
        },
    ]);

    $reply = $this->loop->runApprovedPlan($this->session->fresh(), new ToolContext($this->client, $this->target, $scan));

    expect($reply->isi)->toContain('dibatalkan')
        ->and($this->session->chatMessages()->where('isi', 'like', '%ringkasan%')->exists())->toBeFalse()
        ->and($this->session->chatMessages()->where('isi', '')->exists())->toBeFalse()
        ->and($scan->fresh()->status)->toBe(Scan::CANCELLED);
});
