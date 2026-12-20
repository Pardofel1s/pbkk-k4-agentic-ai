<?php

namespace App\Filament\Pages;

use App\Services\Llm\LlmConfig;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;

/**
 * Admin portal page for managing encrypted LLM settings without editing .env
 * (especially useful when packaged as a NativePHP desktop executable).
 *
 * @property-read Schema $form
 */
class LlmSettings extends Page
{
    protected static ?string $slug = 'llm-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $navigationLabel = 'Pengaturan AI';

    protected static ?string $title = 'Pengaturan AI (LLM)';

    protected static ?int $navigationSort = 4;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('users.manage') ?? false;
    }

    public function mount(LlmConfig $llmConfig): void
    {
        $this->form->fill($llmConfig->formDefaults());
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Gateway AI (OpenAI-compatible)')
                    ->description('Disimpan di database lokal SQLite dan berlaku langsung untuk chat, agent, serta queue worker.')
                    ->schema([
                        TextInput::make('base_url')
                            ->label('Base URL gateway AI')
                            ->placeholder('https://senopati.lab-alpro.com/llm-gateway/v1')
                            ->required()
                            ->url()
                            ->rules(['url:http,https'])
                            ->maxLength(255),
                        TextInput::make('model')
                            ->label('Model utama')
                            ->placeholder('qwen3.5:35b')
                            ->required()
                            ->maxLength(120),
                        TextInput::make('api_key')
                            ->label('API key')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->maxLength(500)
                            ->placeholder(fn (): string => app(LlmConfig::class)->hasApiKey()
                                ? 'Kosongkan untuk mempertahankan API key saat ini'
                                : 'Masukkan API key AI')
                            ->helperText(fn (): string => match (app(LlmConfig::class)->apiKeySource()) {
                                'database' => 'Status saat ini: API key tersimpan terenkripsi di aplikasi. Kosongkan jika tidak ingin mengubahnya.',
                                'env' => 'Status saat ini: memakai API key dari file .env server. Isi kolom ini untuk menimpanya dari aplikasi.',
                                default => 'Status saat ini: API key kosong. Masukkan key untuk mengaktifkan gateway AI.',
                            }),
                    ])
                    ->columns(2),
                Section::make('Ollama Lokal')
                    ->description('Jika aktif, Jejaksa mencoba Ollama lokal lebih dulu sebelum fallback ke gateway AI.')
                    ->schema([
                        Toggle::make('ollama_enabled')
                            ->label('Aktifkan Ollama lokal sebagai penyedia utama')
                            ->live()
                            ->columnSpanFull(),
                        TextInput::make('ollama_base_url')
                            ->label('Base URL Ollama')
                            ->placeholder('http://127.0.0.1:11434/v1')
                            ->url()
                            ->rules(['url:http,https'])
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => (bool) $get('ollama_enabled'))
                            ->required(fn (Get $get): bool => (bool) $get('ollama_enabled')),
                        TextInput::make('ollama_model')
                            ->label('Model Ollama')
                            ->placeholder('qwen3:14b')
                            ->maxLength(120)
                            ->visible(fn (Get $get): bool => (bool) $get('ollama_enabled'))
                            ->required(fn (Get $get): bool => (bool) $get('ollama_enabled')),
                    ])
                    ->columns(2),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label('Simpan konfigurasi AI')
                            ->submit('save'),
                        Action::make('testConnection')
                            ->label('Uji koneksi')
                            ->color('gray')
                            ->action('testConnection'),
                        Action::make('clearApiKey')
                            ->label('Hapus API key tersimpan')
                            ->color('danger')
                            ->visible(fn (): bool => app(LlmConfig::class)->hasStoredApiKey())
                            ->action('clearApiKey'),
                    ]),
                ]),
        ]);
    }

    public function save(LlmConfig $llmConfig): void
    {
        try {
            abort_unless(static::canAccess(), 403);
            $state = $this->form->getState();
            $llmConfig->save($state, 'data.api_key');
        } finally {
            $this->data['api_key'] = '';
        }

        $this->form->fill($llmConfig->formDefaults());

        Notification::make()
            ->title('Konfigurasi AI disimpan')
            ->body('Perubahan langsung berlaku untuk agent, chat API, dan queue worker.')
            ->success()
            ->send();
    }

    public function testConnection(LlmConfig $llmConfig): void
    {
        try {
            abort_unless(static::canAccess(), 403);
            $state = $this->form->getState();
            $result = $llmConfig->testConnection($state);
        } finally {
            $this->data['api_key'] = '';
        }

        $notification = Notification::make()
            ->title($result['summary'])
            ->body(implode(' ', $result['details']));

        if ($result['ok']) {
            $notification->success()->send();
        } else {
            $notification->danger()->send();
        }
    }

    public function clearApiKey(LlmConfig $llmConfig): void
    {
        abort_unless(static::canAccess(), 403);

        $llmConfig->clearApiKey();
        $this->data['api_key'] = '';

        Notification::make()
            ->title('API key tersimpan dihapus')
            ->body('Key bawaan .env dipakai jika tersedia dan alamat gateway cocok.')
            ->success()
            ->send();
    }
}
