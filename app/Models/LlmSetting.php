<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;

/**
 * Single-row application-wide LLM settings stored in SQLite so desktop
 * (NativePHP) and web users can configure AI credentials without editing .env.
 */
#[Fillable(['base_url', 'model', 'api_key', 'ollama_enabled', 'ollama_base_url', 'ollama_model'])]
#[Hidden(['api_key'])]
class LlmSetting extends Model
{
    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'ollama_enabled' => 'boolean',
        ];
    }
}
