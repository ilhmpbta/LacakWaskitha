<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('agent_runs', function (Blueprint $table): void {
            // The agent's structured verdict, as parsed from its final answer.
            // The prose stays in final_response; this is the machine-readable
            // form, so a status is never inferred from regexing prose.
            $table->json('conclusion_json')->nullable()->after('final_response');
        });
    }

    public function down(): void
    {
        Schema::table('agent_runs', function (Blueprint $table): void {
            $table->dropColumn('conclusion_json');
        });
    }
};
