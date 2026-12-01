<?php

use App\Models\ChatSession;
use App\Models\Target;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;

function analyst(): User
{
    return User::factory()->create()->assignRole('analyst');
}

function demoTarget(): Target
{
    return Target::factory()->create([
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

it('runs a full live agent turn: prompt, tool call, answer', function () {
    $user = analyst();
    $target = demoTarget();
    fakeAgentConversation();

    $this->actingAs($user);

    $component = Volt::test('agent.chat')
        ->call('startSession')
        ->set('targetId', $target->id)
        ->set('prompt', 'Periksa header keamanan target.')
        ->call('send');

    $session = ChatSession::query()->firstWhere('user_id', $user->id);

    expect($session->chatMessages()->where('role', 'user')->count())->toBe(1)
        ->and($session->chatMessages()->where('role', 'assistant')->where('isi', 'like', '%Content-Security-Policy%')->exists())->toBeTrue()
        ->and($session->chatMessages()->whereHas('toolCalls')->exists())->toBeTrue();

    $component->assertSet('prompt', '');
});

it('renders agent markdown but strips raw html from the llm', function () {
    $user = analyst();
    demoTarget();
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

    $this->actingAs(analyst());
    Volt::test('agent.chat')->call('startSession')->assertOk();

    $this->actingAs(User::factory()->create()->assignRole('client'));
    Volt::test('agent.chat')->call('startSession')->assertForbidden();
});

it('switches the chat to the selected session from the sidebar event', function () {
    $user = analyst();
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
    $otherSession = analyst()->chatSessions()->create(['model_llm' => 'qwen3:14b']);

    $this->actingAs(analyst());

    Volt::test('agent.chat')
        ->dispatch('agent-session-selected', sessionId: $otherSession->id)
        ->assertNotFound();
});

it('shows user code as text in the code panel for the selected session', function () {
    $user = analyst();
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
