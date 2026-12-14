<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tool_execution_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_run_id')
                ->constrained('agent_runs')
                ->cascadeOnDelete();
            // The agent runs autonomously from an incident, so there is no
            // acting user; the column stays for the audit contract and is set
            // when an action is ever taken on a user's behalf.
            $table->foreignId('user_id')->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('incident_id', 32)->nullable();
            $table->string('tool_name', 64);
            $table->json('arguments_payload');
            $table->string('status', 16);
            $table->text('output_summary')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->timestamps();

            $table->index(['incident_id', 'created_at']);
            $table->index(['tool_name', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tool_execution_logs');
    }
};
