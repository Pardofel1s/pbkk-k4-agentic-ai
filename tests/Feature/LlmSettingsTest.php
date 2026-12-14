<?php

use App\Filament\Pages\LlmSettings;
use App\Models\LlmSetting;
use App\Models\User;
use App\Services\Llm\LlmClient;
use App\Services\Llm\LlmConfig;
use App\Tools\ToolRegistry;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Livewire\Volt\Volt;

beforeEach(function () {
    config()->set('llm.base_url', 'https://env-llm.test/v1');
    config()->set('llm.model', 'env-model');
    config()->set('llm.api_key', 'env-fallback-key');
    config()->set('llm.ollama.enabled', true);
    config()->set('llm.ollama.base_url', 'http://127.0.0.1:11434/v1');
    config()->set('llm.ollama.model', 'ollama-env-model');
});

describe('LlmConfig storage and runtime resolution', function () {
    it('encrypts the stored API key at rest, hides it from serialization, and preserves it on blank updates', function () {
        $config = app(LlmConfig::class);
        $plainKey = 'sk-desktop-secret-12345';

        $record = $config->save([
            'base_url' => 'https://gateway.test/v1/',
            'model' => 'qwen3.5:35b',
            'api_key' => $plainKey,
            'ollama_enabled' => false,
            'ollama_base_url' => 'http://127.0.0.1:11434/v1',
            'ollama_model' => 'qwen3:14b',
        ]);

        $rawDbValue = DB::table('llm_settings')->where('id', $record->id)->value('api_key');

        expect($rawDbValue)->not->toBeNull()
            ->and($rawDbValue)->not->toBe($plainKey)
            ->and($record->toArray())->not->toHaveKey('api_key')
            ->and($config->apiKey())->toBe($plainKey)
            ->and($config->apiKeySource())->toBe('database')
            ->and($config->baseUrl())->toBe('https://gateway.test/v1')
            ->and($config->model())->toBe('qwen3.5:35b')
            ->and($config->ollamaEnabled())->toBeFalse()
            ->and($config->formDefaults()['api_key'])->toBe('');

        // Updating other fields with blank api_key must preserve the existing encrypted key.
        $config->save([
            'base_url' => 'https://gateway.test/v1',
            'model' => 'qwen3:14b',
            'api_key' => '',
            'ollama_enabled' => false,
            'ollama_base_url' => '',
            'ollama_model' => '',
        ]);

        expect(LlmSetting::query()->count())->toBe(1)
            ->and($config->apiKey())->toBe($plainKey)
            ->and($config->model())->toBe('qwen3:14b');

        // Clearing the stored key falls back to .env (config/llm.php).
        $config->clearApiKey();

        expect($config->hasStoredApiKey())->toBeFalse()
            ->and($config->apiKeySource())->toBe('env')
            ->and($config->apiKey())->toBe('env-fallback-key');
    });

    it('overrides LlmClient provider settings immediately from the database without touching .env', function () {
        app(LlmConfig::class)->save([
            'base_url' => 'https://custom-gateway.test/v1',
            'model' => 'qwen3.5:35b',
            'api_key' => 'db-runtime-key',
            'ollama_enabled' => false,
            'ollama_base_url' => 'http://127.0.0.1:11434/v1',
            'ollama_model' => 'qwen3:14b',
        ]);

        Http::fake([
            'custom-gateway.test/*' => Http::response([
                'model' => 'qwen3.5:35b',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'Siap dari DB.']]],
            ]),
        ]);

        $client = new LlmClient(new ToolRegistry([]));
        $reply = $client->chat([['role' => 'user', 'content' => 'Halo']]);

        expect($reply->content)->toBe('Siap dari DB.');

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://custom-gateway.test/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer db-runtime-key')
            && $request->data()['model'] === 'qwen3.5:35b');
    });
});

describe('Client /settings AI configuration', function () {
    it('lets a client with chat.use save settings, test connection, and clear the stored key without leaking secrets', function () {
        $client = User::factory()->create()->assignRole('client');
        $this->actingAs($client);

        $secret = 'sk-client-never-echo-999';

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->set('llmForm.base_url', 'https://senopati.test/v1')
            ->set('llmForm.model', 'qwen3.5:9b')
            ->set('llmForm.api_key', $secret)
            ->set('llmForm.ollama_enabled', false)
            ->call('saveLlmSettings')
            ->assertHasNoErrors()
            ->assertSet('llmForm.api_key', '')
            ->assertDontSee($secret)
            ->assertSee('Tersimpan di aplikasi');

        $this->get('/settings')
            ->assertOk()
            ->assertSee('Tersimpan di aplikasi')
            ->assertDontSee($secret);

        Http::fake([
            'senopati.test/v1/models' => Http::response(['data' => [['id' => 'qwen3.5:9b'], ['id' => 'qwen3:14b']]], 200),
        ]);

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('testLlmConnection')
            ->assertHasNoErrors()
            ->assertSet('llmTestResult.ok', true)
            ->assertSee('Koneksi ke gateway AI berhasil.')
            ->assertDontSee($secret);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://senopati.test/v1/models'
            && $request->hasHeader('Authorization', 'Bearer '.$secret));

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('clearStoredLlmApiKey')
            ->assertHasNoErrors();

        expect(app(LlmConfig::class)->hasStoredApiKey())->toBeFalse();
    });

    it('reports authentication failure when gateway rejects the API key during connection test', function () {
        $client = User::factory()->create()->assignRole('client');
        $this->actingAs($client);

        Http::fake([
            'bad-gateway.test/v1/models' => Http::response(['error' => 'Unauthorized'], 401),
        ]);

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->set('llmForm.base_url', 'https://bad-gateway.test/v1')
            ->set('llmForm.model', 'qwen3:14b')
            ->set('llmForm.api_key', 'wrong-key-value')
            ->set('llmForm.ollama_enabled', false)
            ->call('testLlmConnection')
            ->assertSet('llmTestResult.ok', false)
            ->assertSee('API key ditolak oleh gateway AI')
            ->assertDontSee('wrong-key-value');
    });

    it('validates URLs and refuses accounts without chat.use or users.manage permission', function () {
        $client = User::factory()->create()->assignRole('client');
        $this->actingAs($client);

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->set('llmForm.base_url', 'javascript:alert(1)')
            ->set('llmForm.model', '')
            ->set('llmForm.ollama_enabled', true)
            ->set('llmForm.ollama_base_url', '')
            ->call('saveLlmSettings')
            ->assertHasErrors(['llmForm.base_url', 'llmForm.model', 'llmForm.ollama_base_url']);

        $unprivileged = User::factory()->create();
        $this->actingAs($unprivileged);

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->assertDontSee('Simpan konfigurasi AI')
            ->call('saveLlmSettings')
            ->assertForbidden();

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('testLlmConnection')
            ->assertForbidden();

        Volt::test('pages.workspace', ['area' => 'settings'])
            ->call('clearStoredLlmApiKey')
            ->assertForbidden();
    });
});

describe('Admin /admin/llm-settings Filament page', function () {
    beforeEach(function () {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    });

    it('lets an admin with users.manage save encrypted settings, test connection, and clear the stored key', function () {
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);

        $this->get('/admin/llm-settings')->assertOk();

        $secret = 'sk-admin-secret-777';

        Livewire::test(LlmSettings::class)
            ->fillForm([
                'base_url' => 'https://admin-gateway.test/v1',
                'model' => 'qwen3.5:35b',
                'api_key' => $secret,
                'ollama_enabled' => false,
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertSet('data.api_key', '')
            ->assertDontSee($secret);

        expect(app(LlmConfig::class)->apiKey())->toBe($secret)
            ->and(app(LlmConfig::class)->baseUrl())->toBe('https://admin-gateway.test/v1');

        Http::fake([
            'admin-gateway.test/v1/models' => Http::response(['data' => [['id' => 'qwen3.5:35b']]], 200),
        ]);

        Livewire::test(LlmSettings::class)
            ->call('testConnection')
            ->assertNotified('Koneksi ke gateway AI berhasil.');

        Livewire::test(LlmSettings::class)
            ->call('clearApiKey')
            ->assertNotified('API key tersimpan dihapus');

        expect(app(LlmConfig::class)->hasStoredApiKey())->toBeFalse();
    });

    it('forbids clients and roleless accounts from opening /admin/llm-settings', function (?string $role) {
        $user = User::factory()->create();

        if ($role !== null) {
            $user->assignRole($role);
        }

        $this->actingAs($user)->get('/admin/llm-settings')->assertForbidden();
    })->with(['client' => 'client', 'no role' => null]);
});
