<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('llm_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('base_url')->nullable();
            $table->string('model', 120)->nullable();
            $table->text('api_key')->nullable();
            $table->boolean('ollama_enabled')->nullable();
            $table->string('ollama_base_url')->nullable();
            $table->string('ollama_model', 120)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('llm_settings');
    }
};
