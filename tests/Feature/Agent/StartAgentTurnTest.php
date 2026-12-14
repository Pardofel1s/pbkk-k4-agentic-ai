<?php

use App\Jobs\RunAgentTurn;
use App\Models\AllowedHost;
use App\Models\ChatMessage;
use App\Models\ChatSession;
use App\Models\Scan;
use App\Models\Target;
use App\Models\User;
use App\Services\Agent\StartAgentTurn;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Queue::fake();

    $this->client = User::factory()->create()->assignRole('client');
    $this->target = Target::factory()->for($this->client)->create(['status_verifikasi' => Target::VERIFIED]);
    $this->session = ChatSession::factory()->for($this->client)->create();
    $this->start = app(StartAgentTurn::class);
});

it('saves the prompt and queues the agent for an authorized owner on a verified target', function () {
    $message = $this->start->handle($this->client, $this->session, $this->target, 'Cek header keamanan');

    expect($message->role)->toBe('user')
        ->and($message->isi)->toBe('Cek header keamanan')
        ->and($message->chat_session_id)->toBe($this->session->id);

    Queue::assertPushed(RunAgentTurn::class, fn (RunAgentTurn $job) => $job->chatSessionId === $this->session->id
        && $job->userId === $this->client->id
        && $job->targetId === $this->target->id
        && $job->scanId === null);
});

it('passes the scan along when it belongs to the target', function () {
    $scan = Scan::factory()->for($this->target)->create();

    $this->start->handle($this->client, $this->session, $this->target, 'Cek header', $scan);

    Queue::assertPushed(RunAgentTurn::class, fn (RunAgentTurn $job) => $job->scanId === $scan->id);
});

it('refuses a second prompt while the first turn is still running', function () {
    expect(StartAgentTurn::isBusy($this->session))->toBeFalse();

    $this->start->handle($this->client, $this->session, $this->target, 'Prompt pertama');

    expect(StartAgentTurn::isBusy($this->session))->toBeTrue()
        ->and(fn () => $this->start->handle($this->client, $this->session, $this->target, 'Prompt kedua'))
        ->toThrow(ValidationException::class, 'masih memproses');

    expect($this->session->chatMessages()->pluck('isi')->all())->toBe(['Prompt pertama']);
    Queue::assertPushed(RunAgentTurn::class, 1);
});

it('lets another session start a turn at the same time', function () {
    $otherSession = ChatSession::factory()->for($this->client)->create();

    $this->start->handle($this->client, $this->session, $this->target, 'Sesi satu');
    $this->start->handle($this->client, $otherSession, $this->target, 'Sesi dua');

    Queue::assertPushed(RunAgentTurn::class, 2);
});

describe('refused requests save and queue nothing', function () {
    afterEach(function () {
        expect(ChatMessage::query()->count())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('refuses users without chat.use and scans.run, such as the admin', function () {
        $admin = User::query()->firstWhere('email', config('auth.admin.email'));
        $session = ChatSession::factory()->for($admin)->create();

        expect(fn () => $this->start->handle($admin, $session, $this->target, 'Cek header'))
            ->toThrow(AuthorizationException::class);
    });

    it("refuses another client's verified target", function () {
        $target = Target::factory()->create(['status_verifikasi' => Target::VERIFIED]);

        expect(fn () => $this->start->handle($this->client, $this->session, $target, 'Cek header'))
            ->toThrow(AuthorizationException::class);
    });

    it('refuses targets that are not verified', function (string $status) {
        $target = Target::factory()->for($this->client)->create(['status_verifikasi' => $status]);

        expect(fn () => $this->start->handle($this->client, $this->session, $target, 'Cek header'))
            ->toThrow(AuthorizationException::class);
    })->with([Target::PENDING, Target::REJECTED]);

    it("refuses another user's chat session", function () {
        $otherSession = ChatSession::factory()->for(User::factory()->create()->assignRole('client'))->create();

        expect(fn () => $this->start->handle($this->client, $otherSession, $this->target, 'Cek header'))
            ->toThrow(AuthorizationException::class);
    });

    it('refuses a scan of another target', function () {
        $scan = Scan::factory()->create();

        expect(fn () => $this->start->handle($this->client, $this->session, $this->target, 'Cek header', $scan))
            ->toThrow(AuthorizationException::class);
    });

    it('requires a prompt', function () {
        expect(fn () => $this->start->handle($this->client, $this->session, $this->target, ''))
            ->toThrow(ValidationException::class);
    });
});

it('binds a session to one target and rejects switching targets on the same session', function () {
    $otherTarget = Target::factory()->for($this->client)->create(['status_verifikasi' => Target::VERIFIED]);

    $this->start->handle($this->client, $this->session, $this->target, 'Audit target pertama');

    expect($this->session->fresh()->target_id)->toBe($this->target->id);

    // Release the lock to simulate turn completion before sending a second prompt.
    \Illuminate\Support\Facades\Cache::lock(StartAgentTurn::lockName($this->session->id))->forceRelease();

    expect(fn () => $this->start->handle($this->client, $this->session->fresh(), $otherTarget, 'Coba ganti target'))
        ->toThrow(ValidationException::class, 'terikat ke target lain');
});

it('approving a proposed plan starts a real scan through StartScan and links it to the session', function () {
    // StartScan only scans whitelisted hosts; the factory gives a random one.
    AllowedHost::factory()->create(['host' => parse_url($this->target->base_url, PHP_URL_HOST)]);

    $this->session->update([
        'target_id' => $this->target->id,
        'pending_plan' => [
            'status' => 'awaiting_approval',
            'assistant_message' => [
                'role' => 'assistant',
                'content' => null,
                'tool_calls' => [[
                    'id' => 'call_1',
                    'type' => 'function',
                    'function' => ['name' => 'check_security_headers', 'arguments' => json_encode(['url' => $this->target->base_url])],
                ]],
            ],
            'steps' => [[
                'id' => 'call_1',
                'tool_name' => 'check_security_headers',
                'arguments' => ['url' => $this->target->base_url],
                'url' => $this->target->base_url,
                'registered' => true,
                'denied_by_path' => null,
                'approved' => true,
            ]],
        ],
    ]);

    $scan = $this->start->approvePlan($this->client, $this->session, ['call_1']);

    expect($scan)->not->toBeNull()
        ->and($scan->target_id)->toBe($this->target->id)
        ->and($scan->fresh()->chat_session_id)->toBe($this->session->id)
        ->and($this->session->scans()->count())->toBe(1);

    // The summary turn is chained after RunScan, so it starts only once the scan is done.
    Queue::assertPushedWithChain(\App\Jobs\RunScan::class, [RunAgentTurn::class], fn (\App\Jobs\RunScan $job): bool => $job->scanId === $scan->id);
    Queue::assertNotPushed(RunAgentTurn::class);

    $summary = unserialize(Queue::pushed(\App\Jobs\RunScan::class)->sole()->chained[0]);
    expect($summary->executeApprovedPlan)->toBeTrue()->and($summary->scanId)->toBe($scan->id);
});

it('allows rejecting a proposed plan without starting any scan or tool', function () {
    $this->session->update([
        'target_id' => $this->target->id,
        'pending_plan' => [
            'status' => 'awaiting_approval',
            'steps' => [['id' => 'call_1', 'tool_name' => 'check_security_headers', 'approved' => true]],
        ],
    ]);

    $this->start->rejectPlan($this->client, $this->session);

    expect($this->session->fresh()->hasPendingPlan())->toBeFalse()
        ->and($this->session->scans()->count())->toBe(0)
        ->and($this->session->chatMessages()->latest('id')->first()->isi)->toContain('dibatalkan');

    Queue::assertNothingPushed();
});
