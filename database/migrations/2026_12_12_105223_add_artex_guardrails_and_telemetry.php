<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('artex_missions', function (Blueprint $table): void {
            $table->boolean('sync_to_findings')->default(true)->after('require_approval');
            $table->unsignedInteger('token_budget')->default(20000)->after('max_cycles');
            $table->unsignedInteger('tokens_used')->default(0)->after('token_budget');
            $table->json('deny_paths')->nullable()->after('tokens_used');
        });

        Schema::table('artex_intents', function (Blueprint $table): void {
            $table->unsignedInteger('duration_ms')->nullable()->after('worker_name');
        });
    }

    public function down(): void
    {
        Schema::table('artex_intents', function (Blueprint $table): void {
            $table->dropColumn('duration_ms');
        });

        Schema::table('artex_missions', function (Blueprint $table): void {
            $table->dropColumn(['sync_to_findings', 'token_budget', 'tokens_used', 'deny_paths']);
        });
    }
};
