<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('artex_missions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('target_id')->constrained()->cascadeOnDelete();
            $table->foreignId('scan_id')->nullable()->constrained()->nullOnDelete();
            $table->text('objective');
            $table->string('model_llm', 120)->nullable();
            $table->boolean('require_approval')->default(false);
            $table->string('status', 32)->default('queued')->index();
            $table->unsignedTinyInteger('current_cycle')->default(0);
            $table->unsignedTinyInteger('max_cycles')->default(2);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->longText('summary')->nullable();
            $table->text('error_msg')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('artex_intents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('artex_mission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('tool_call_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('cycle')->default(1);
            $table->string('title', 180);
            $table->string('pillar', 32)->default('VA');
            $table->string('tool_name', 100);
            $table->string('target_url', 500);
            $table->json('arguments')->nullable();
            $table->text('rationale')->nullable();
            $table->unsignedTinyInteger('priority')->default(50);
            $table->string('status', 32)->default('pending')->index();
            $table->string('worker_name', 64)->nullable();
            $table->text('result_summary')->nullable();
            $table->text('error_msg')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('artex_graph_nodes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('artex_mission_id')->constrained()->cascadeOnDelete();
            $table->string('graph_type', 24)->index(); // asset | exploration
            $table->string('node_key', 191);
            $table->string('kind', 40);
            $table->string('label', 255);
            $table->string('status', 32)->default('discovered');
            $table->string('severity', 20)->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['artex_mission_id', 'graph_type', 'node_key'], 'artex_nodes_mission_graph_key_unique');
        });

        Schema::create('artex_graph_edges', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('artex_mission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_node_id')->constrained('artex_graph_nodes')->cascadeOnDelete();
            $table->foreignId('target_node_id')->constrained('artex_graph_nodes')->cascadeOnDelete();
            $table->string('relation', 40);
            $table->timestamps();

            $table->unique(
                ['artex_mission_id', 'source_node_id', 'target_node_id', 'relation'],
                'artex_edges_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('artex_graph_edges');
        Schema::dropIfExists('artex_graph_nodes');
        Schema::dropIfExists('artex_intents');
        Schema::dropIfExists('artex_missions');
    }
};
