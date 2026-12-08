<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workflow_conversations', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->foreignUuid('flow_id')->constrained('flow')->cascadeOnDelete();
            $table->longText('state');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workflow_conversations');
    }
};
