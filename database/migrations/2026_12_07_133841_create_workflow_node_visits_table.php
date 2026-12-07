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
        Schema::create('workflow_node_visits', function (Blueprint $table): void {
            $table->foreignUuid('run_id')->constrained('workflow_runs')->cascadeOnDelete();
            $table->string('node_id', 120);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->primary(['run_id', 'node_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workflow_node_visits');
    }
};
