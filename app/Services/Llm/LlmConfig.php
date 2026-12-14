<?php

namespace App\Services\Llm;

use App\Models\LlmSetting;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Throwable;

/**
 * Resolves effective LLM configuration at runtime by layering encrypted
 * database settings (managed in-app for NativePHP desktop and web) on top of
 * config/llm.php defaults from .env.
 */
class LlmConfig
{
    public function stored(): ?LlmSetting
    {
        try {
            if (! Schema::hasTable('llm_settings')) {
                return null;
            }

            return LlmSetting::query()->orderBy('id')->first();
        } catch (Throwable) {
            return null;
        }
    }

    public function baseUrl(): string
    {
        return $this->effectiveBaseUrl($this->stored());
    }

    public function model(): string
    {
        $stored = $this->stored();

        return trim((string) ($stored?->model ?: config('llm.model', '')));
    }

    public function apiKey(): ?string
    {
        return $this->effectiveApiKey($this->stored());
    }

    public function hasStoredApiKey(): bool
    {
        return $this->storedApiKey($this->stored()) !== null;
    }

    public function hasApiKey(): bool
    {
        return $this->apiKey() !== null;
    }

    /**
     * @return 'database'|'env'|'none'
     */
    public function apiKeySource(): string
    {
        $record = $this->stored();

        if ($this->storedApiKey($record) !== null) {
            return 'database';
        }

        return $this->effectiveApiKey($record) !== null ? 'env' : 'none';
    }

    public function ollamaEnabled(): bool
    {
        $stored = $this->stored();

        if ($stored !== null && $stored->ollama_enabled !== null) {
            return (bool) $stored->ollama_enabled;
        }

        return (bool) config('llm.ollama.enabled', false);
    }

    public function ollamaBaseUrl(): string
    {
        $stored = $this->stored();

        return rtrim(trim((string) ($stored?->ollama_base_url ?: config('llm.ollama.base_url', ''))), '/');
    }

    public function ollamaModel(): string
    {
        $stored = $this->stored();

        return trim((string) ($stored?->ollama_model ?: config('llm.ollama.model', '')));
    }

    /**
     * @return array{base_url: string, model: string, api_key: ?string, connect_timeout: int, timeout: int}
     */
    public function remoteProvider(): array
    {
        $record = $this->stored();

        return [
            'base_url' => $this->effectiveBaseUrl($record),
            'model' => trim((string) ($record?->model ?: config('llm.model', ''))),
            'api_key' => $this->effectiveApiKey($record),
            'connect_timeout' => 5,
            'timeout' => (int) config('llm.timeout', 120),
        ];
    }

    /**
     * @return array{base_url: string, model: string, connect_timeout: int, timeout: int}
     */
    public function ollamaProvider(): array
    {
        return [
            'base_url' => $this->ollamaBaseUrl(),
            'model' => $this->ollamaModel(),
            'connect_timeout' => (int) config('llm.ollama.connect_timeout', 5),
            'timeout' => (int) config('llm.ollama.timeout', 60),
        ];
    }

    /**
     * Form defaults for both Client /settings and Filament /admin.
     * Never pre-fills the plaintext API key back into the browser.
     *
     * @return array{base_url: string, model: string, api_key: string, ollama_enabled: bool, ollama_base_url: string, ollama_model: string}
     */
    public function formDefaults(): array
    {
        return [
            'base_url' => $this->baseUrl(),
            'model' => $this->model(),
            'api_key' => '',
            'ollama_enabled' => $this->ollamaEnabled(),
            'ollama_base_url' => $this->ollamaBaseUrl(),
            'ollama_model' => $this->ollamaModel(),
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function validationRules(string $prefix = ''): array
    {
        return [
            "{$prefix}base_url" => ['required', 'string', 'url:http,https', 'max:255'],
            "{$prefix}model" => ['required', 'string', 'max:120'],
            "{$prefix}api_key" => ['nullable', 'string', 'max:500'],
            "{$prefix}ollama_enabled" => ['required', 'boolean'],
            "{$prefix}ollama_base_url" => ["required_if:{$prefix}ollama_enabled,true", 'nullable', 'string', 'url:http,https', 'max:255'],
            "{$prefix}ollama_model" => ["required_if:{$prefix}ollama_enabled,true", 'nullable', 'string', 'max:120'],
        ];
    }

    /**
     * Persist updated LLM settings. A blank API key preserves the encrypted key
     * for edits within the same origin.
     *
     * @param  array{base_url: string, model: string, api_key?: ?string, ollama_enabled: bool, ollama_base_url?: ?string, ollama_model?: ?string}  $data
     */
    public function save(array $data, string $apiKeyField = 'api_key'): LlmSetting
    {
        return DB::transaction(function () use ($data, $apiKeyField): LlmSetting {
            $record = LlmSetting::query()->orderBy('id')->lockForUpdate()->first() ?? new LlmSetting();
            $baseUrl = rtrim(trim($data['base_url']), '/');
            $incomingKey = trim((string) ($data['api_key'] ?? ''));

            if ($incomingKey === '' && $record->getRawOriginal('api_key') !== null
                && ! $this->sameOrigin($baseUrl, $this->effectiveBaseUrl($record))) {
                throw ValidationException::withMessages([
                    $apiKeyField => 'Untuk alamat gateway baru, isi API key yang baru atau hapus key tersimpan terlebih dahulu.',
                ]);
            }

            $record->base_url = $baseUrl;
            $record->model = trim($data['model']);
            $record->ollama_enabled = (bool) $data['ollama_enabled'];

            $ollamaBaseUrl = trim((string) ($data['ollama_base_url'] ?? ''));
            $ollamaModel = trim((string) ($data['ollama_model'] ?? ''));

            $record->ollama_base_url = $ollamaBaseUrl !== '' ? rtrim($ollamaBaseUrl, '/') : null;
            $record->ollama_model = $ollamaModel !== '' ? $ollamaModel : null;

            if ($incomingKey !== '') {
                $record->api_key = $incomingKey;
            }

            $record->save();

            return $record;
        });
    }

    /**
     * Clear the encrypted API key, allowing the default key on its own origin.
     */
    public function clearApiKey(): void
    {
        $record = LlmSetting::query()->orderBy('id')->first();

        if ($record === null) {
            return;
        }

        $record->api_key = null;
        $record->save();
    }

    /**
     * Probe the configured OpenAI-compatible /models endpoint(s) without ever
     * echoing or logging the API key.
     *
     * @param  array{base_url?: ?string, api_key?: ?string, ollama_enabled?: ?bool, ollama_base_url?: ?string}  $overrides
     * @return array{ok: bool, summary: string, details: list<string>}
     */
    public function testConnection(array $overrides = []): array
    {
        $record = $this->stored();
        $effectiveBaseUrl = $this->effectiveBaseUrl($record);
        $baseUrl = rtrim(trim((string) ($overrides['base_url'] ?? '')), '/');
        $baseUrl = $baseUrl !== '' ? $baseUrl : $effectiveBaseUrl;

        $incomingKey = trim((string) ($overrides['api_key'] ?? ''));
        $apiKey = $incomingKey !== '' ? $incomingKey : null;

        if ($apiKey === null && $this->sameOrigin($baseUrl, $effectiveBaseUrl)) {
            $apiKey = $this->effectiveApiKey($record);
        }

        $ollamaEnabled = array_key_exists('ollama_enabled', $overrides)
            ? (bool) $overrides['ollama_enabled']
            : $this->ollamaEnabled();

        $ollamaBaseUrl = rtrim(trim((string) ($overrides['ollama_base_url'] ?? '')), '/');
        $ollamaBaseUrl = $ollamaBaseUrl !== '' ? $ollamaBaseUrl : $this->ollamaBaseUrl();

        $details = [];
        $ollamaOk = false;

        if ($ollamaEnabled && $ollamaBaseUrl !== '') {
            $ollamaProbe = $this->probeEndpoint($ollamaBaseUrl, null, 3, 5);
            $ollamaOk = $ollamaProbe['ok'];
            $details[] = 'Ollama lokal: '.$ollamaProbe['message'];
        }

        $remoteProbe = $this->probeEndpoint($baseUrl, $apiKey, 5, 10);
        $remoteOk = $remoteProbe['ok'];
        $remoteAuthFailed = in_array($remoteProbe['status'], [401, 403], true);
        $details[] = 'Gateway AI: '.$remoteProbe['message'];

        $ok = $ollamaEnabled
            ? (($ollamaOk && ! $remoteAuthFailed) || $remoteOk)
            : $remoteOk;

        $summary = match (true) {
            $ok && $remoteOk && $ollamaEnabled && $ollamaOk => 'Koneksi berhasil ke Ollama lokal dan gateway AI.',
            $ok && $remoteOk => 'Koneksi ke gateway AI berhasil.',
            $ok && $ollamaOk => 'Ollama lokal aktif; gateway AI cadangan belum terjangkau.',
            $remoteAuthFailed => 'API key ditolak oleh gateway AI. Periksa kembali key Anda.',
            default => 'Gagal terhubung ke layanan AI. Periksa Base URL, API key, atau jaringan.',
        };

        return [
            'ok' => $ok,
            'summary' => $summary,
            'details' => $details,
        ];
    }

    /**
     * @return array{ok: bool, status: ?int, message: string}
     */
    private function probeEndpoint(string $baseUrl, ?string $apiKey, int $connectTimeout, int $timeout): array
    {
        $host = parse_url($baseUrl, PHP_URL_HOST) ?: $baseUrl;

        if ($baseUrl === '') {
            return ['ok' => false, 'status' => null, 'message' => 'Base URL belum diisi.'];
        }

        try {
            $request = Http::baseUrl($baseUrl)
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->acceptJson();

            if ($apiKey !== null && $apiKey !== '') {
                $request->withToken($apiKey);
            }

            $response = $request->get('/models');
            $status = $response->status();

            if ($response->successful()) {
                $models = $response->json('data');
                $count = is_array($models) ? count($models) : null;
                $suffix = $count !== null ? " ({$count} model terdeteksi)" : '';

                return ['ok' => true, 'status' => $status, 'message' => "Terhubung ke {$host}{$suffix}."];
            }

            if (in_array($status, [401, 403], true)) {
                return ['ok' => false, 'status' => $status, 'message' => "API key ditolak oleh {$host} (HTTP {$status})."];
            }

            return ['ok' => false, 'status' => $status, 'message' => "{$host} merespons HTTP {$status}."];
        } catch (ConnectionException) {
            return ['ok' => false, 'status' => null, 'message' => "Tidak dapat menghubungi {$host}."];
        }
    }

    private function effectiveBaseUrl(?LlmSetting $record): string
    {
        return rtrim(trim((string) ($record?->base_url ?: config('llm.base_url', ''))), '/');
    }

    private function effectiveApiKey(?LlmSetting $record): ?string
    {
        $storedKey = $this->storedApiKey($record);
        if ($storedKey !== null) {
            return $storedKey;
        }

        $envKey = trim((string) config('llm.api_key', ''));
        $envUrl = trim((string) config('llm.base_url', ''));

        return $envKey !== '' && $this->sameOrigin($this->effectiveBaseUrl($record), $envUrl) ? $envKey : null;
    }

    private function sameOrigin(string $left, string $right): bool
    {
        try {
            $origin = new Uri($left);
            $candidate = new Uri($right);

            return $origin->getHost() !== ''
                && in_array($origin->getScheme(), ['http', 'https'], true)
                && ! UriComparator::isCrossOrigin($origin, $candidate);
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function storedApiKey(?LlmSetting $record): ?string
    {
        if ($record === null) {
            return null;
        }

        try {
            $key = trim((string) ($record->api_key ?? ''));

            return $key !== '' ? $key : null;
        } catch (DecryptException) {
            return null;
        }
    }
}
