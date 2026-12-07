<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->char('delivery_key_hash', 64)->nullable();
            $table->char('delivery_body_hash', 64)->nullable();
            $table->longText('delivery_output')->nullable();
            $table->unique(['flow_id', 'delivery_key_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->dropUnique(['flow_id', 'delivery_key_hash']);
            $table->dropColumn(['delivery_key_hash', 'delivery_body_hash', 'delivery_output']);
        });
    }
};
