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
        Schema::create('deployment_conveyor_steps', function (Blueprint $table) {
            $table->char('id', 64)->primary();
            $table->foreignUuid('request_id')->unique()->constrained('requests')->cascadeOnDelete();
            $table->uuid('process_id');
            $table->boolean('started')->default(false);
            $table->timestamp('expires_at')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('deployment_conveyor_steps');
    }
};
