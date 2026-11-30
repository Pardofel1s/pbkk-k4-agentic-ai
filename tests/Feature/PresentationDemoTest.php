<?php

use App\Models\User;
use App\Tools\ToolRegistry;
use Database\Seeders\PresentationDemoSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;

beforeEach(function () {
    config([
        'demo.enabled' => true,
        'demo.analyst_password' => 'local-demo-password',
        'llm.base_url' => 'https://llm.test/v1',
        'llm.ollama.enabled' => false,
    ]);
});

it('seeds the presentation account and example conversations without duplicating them', function () {
    $this->seed(PresentationDemoSeeder::class);
    $this->seed(PresentationDemoSeeder::class);

    $analyst = User::query()->where('email', PresentationDemoSeeder::ANALYST_EMAIL)->sole();

    expect(Hash::check('local-demo-password', $analyst->password))->toBeTrue()
        ->and($analyst->hasRole('analyst'))->toBeTrue()
        ->and($analyst->targets()->sole()->isVerified())->toBeTrue()
        ->and($analyst->chatSessions()->count())->toBe(2);

    $sample = $analyst->chatSessions()->where('judul', 'Contoh W12 (data seed)')->sole();
    expect($sample->chatMessages()->oldest('id')->pluck('role')->all())->toBe(['user', 'assistant']);
});

it('uses the selected Senopati model for the new session and sends no tools', function () {
    $this->seed(PresentationDemoSeeder::class);
    $analyst = User::query()->where('email', PresentationDemoSeeder::ANALYST_EMAIL)->sole();
    $this->actingAs($analyst);

    Http::preventStrayRequests();
    Http::fake([
        'llm.test/v1/chat/completions' => Http::response([
            'model' => 'qwen3:14b',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'Jawaban demo']]],
        ]),
    ]);

    $chat = Volt::test('agent.chat')
        ->assertSet('newSessionModel', 'qwen3.5:35b')
        ->set('newSessionModel', 'qwen3:14b')
        ->call('startSession')
        ->set('prompt', 'Apa fungsi validasi form?')
        ->call('send')
        ->assertSee('Jawaban demo');

    $session = $analyst->chatSessions()->findOrFail($chat->get('sessionId'));
    expect($session->model_llm)->toBe('qwen3:14b')
        ->and(app(ToolRegistry::class)->all())->toBe([]);

    Http::assertSent(fn (Request $request): bool => $request['model'] === 'qwen3:14b'
        && ! isset($request['tools']));
});

it('rejects models outside the presentation dropdown', function () {
    $this->seed(PresentationDemoSeeder::class);
    $analyst = User::query()->where('email', PresentationDemoSeeder::ANALYST_EMAIL)->sole();
    $this->actingAs($analyst);

    Volt::test('agent.chat')
        ->set('newSessionModel', 'unsupported')
        ->call('startSession')
        ->assertHasErrors('newSessionModel');

    expect($analyst->chatSessions()->count())->toBe(2);
});
