<?php

use App\Filament\Pages\LlmSettings;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Livewire\Volt\Volt;
use Symfony\Component\Process\Process;

const DEFAULT_SENOPATI_URL = 'https://senopati.lab-alpro.com/llm-gateway/v1';
const DEFAULT_SENOPATI_MODEL = 'qwen3.5:35b';

it('ships the Senopati lab-alpro gateway and qwen3.5:35b as config defaults while keeping local Ollama qwen3:14b', function () {
    $script = <<<'PHP'
require 'vendor/autoload.php';
echo json_encode(require 'config/llm.php');
PHP;

    $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
        'LLM_BASE_URL' => false,
        'LLM_MODEL' => false,
        'OLLAMA_MODEL' => false,
    ]);
    $process->mustRun();

    $defaults = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);

    expect($defaults['base_url'])->toBe(DEFAULT_SENOPATI_URL)
        ->and($defaults['model'])->toBe(DEFAULT_SENOPATI_MODEL)
        ->and($defaults['ollama']['model'])->toBe('qwen3:14b');
});

it('documents the new gateway defaults in .env.example without embedding an API key', function () {
    $example = file_get_contents(base_path('.env.example'));

    expect($example)
        ->toContain('LLM_BASE_URL='.DEFAULT_SENOPATI_URL)
        ->toContain('LLM_MODEL='.DEFAULT_SENOPATI_MODEL)
        ->toContain('OLLAMA_MODEL=qwen3:14b')
        ->toContain('LLM_API_KEY=')
        ->not->toContain('senopati.its.ac.id');
});

it('shows the new defaults on desktop settings and probes the new gateway with a faked request', function () {
    config()->set('nativephp-internal.running', true);
    config()->set('llm.base_url', DEFAULT_SENOPATI_URL);
    config()->set('llm.model', DEFAULT_SENOPATI_MODEL);
    config()->set('llm.api_key', null);
    config()->set('llm.ollama.enabled', false);
    config()->set('llm.ollama.model', 'qwen3:14b');

    $client = User::factory()->create()->assignRole('client');
    $this->actingAs($client);

    Http::fake([
        DEFAULT_SENOPATI_URL.'/models' => Http::response(['data' => [['id' => DEFAULT_SENOPATI_MODEL]]], 200),
    ]);

    Volt::test('pages.workspace', ['area' => 'settings'])
        ->assertSet('llmForm.base_url', DEFAULT_SENOPATI_URL)
        ->assertSet('llmForm.model', DEFAULT_SENOPATI_MODEL)
        ->assertSet('llmForm.ollama_model', 'qwen3:14b')
        ->assertSet('llmForm.ollama_enabled', false)
        ->assertSee(DEFAULT_SENOPATI_URL)
        ->assertSee(DEFAULT_SENOPATI_MODEL)
        ->set('llmForm.api_key', 'synthetic-demo-key')
        ->call('testLlmConnection')
        ->assertHasNoErrors()
        ->assertSet('llmTestResult.ok', true)
        ->assertSee('Koneksi ke gateway AI berhasil.')
        ->assertDontSee('synthetic-demo-key');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === DEFAULT_SENOPATI_URL.'/models'
        && $request->hasHeader('Authorization', 'Bearer synthetic-demo-key'));
});

it('shows the new defaults on the Filament admin settings page when nothing is stored yet', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    config()->set('llm.base_url', DEFAULT_SENOPATI_URL);
    config()->set('llm.model', DEFAULT_SENOPATI_MODEL);
    config()->set('llm.ollama.model', 'qwen3:14b');

    $this->actingAs(User::factory()->create()->assignRole('admin'));

    Livewire::test(LlmSettings::class)
        ->assertSet('data.base_url', DEFAULT_SENOPATI_URL)
        ->assertSet('data.model', DEFAULT_SENOPATI_MODEL)
        ->assertSet('data.ollama_model', 'qwen3:14b');
});
