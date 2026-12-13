<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('chat_sessions', function (Blueprint $table) {
            $table->foreignId('target_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->json('pending_plan')->nullable()->after('model_llm');
            $table->json('deny_paths')->nullable()->after('pending_plan');
        });

        Schema::table('scans', function (Blueprint $table) {
            $table->foreignId('chat_session_id')->nullable()->after('target_id')->constrained('chat_sessions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('scans', function (Blueprint $table) {
            $table->dropConstrainedForeignId('chat_session_id');
        });

        Schema::table('chat_sessions', function (Blueprint $table) {
            $table->dropColumn(['pending_plan', 'deny_paths']);
            $table->dropConstrainedForeignId('target_id');
        });
    }
};
