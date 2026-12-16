<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->bigInteger('duration_ms')->nullable();
            $table->timestamp('metrics_rolled_at')->nullable();
            $table->index(['metrics_rolled_at', 'created_at']);
            $table->index(['status', 'created_at']);
        });
        Schema::create('metric_events', function (Blueprint $table): void {
            $table->string('id', 80)->primary();
            $this->dimensions($table);
            $table->uuid('run_id')->nullable()->index();
            $table->uuid('request_id')->nullable()->index();
            $table->string('node_id', 120)->nullable();
            $table->integer('attempt')->default(1);
            $table->timestamp('occurred_at')->index();
            $table->timestamp('queued_at', 3)->nullable();
            $table->timestamp('started_at', 3)->nullable();
            $table->timestamp('finished_at', 3)->nullable();
            $table->timestamp('metrics_rolled_at')->nullable();
            $table->index(['metrics_rolled_at', 'occurred_at']);
            $table->index(['kind', 'status', 'occurred_at']);
            $table->index(['kind', 'finished_at']);
            $table->index(['module', 'operation', 'occurred_at']);
            $table->index(['owner_id', 'occurred_at']);
        });
        Schema::create('metric_rollups', function (Blueprint $table): void {
            $table->char('id', 64)->primary();
            $table->string('grain', 4);
            $table->timestamp('bucket');
            $table->index(['grain', 'bucket']);
            $table->index(['owner_id', 'grain', 'bucket']);
            $this->dimensions($table);
            $table->bigInteger('quantity');
            $table->bigInteger('retries');
            $table->json('histogram');
        });
        Schema::create('metric_workers', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('service');
            $table->timestamp('seen_at')->index();
            $table->bigInteger('memory_bytes');
            $table->double('cpu_seconds')->nullable();
        });
        Schema::create('metric_samples', function (Blueprint $table): void {
            $table->timestamp('minute')->primary();
            $table->integer('waiting');
            $table->integer('running');
            $table->integer('oldest_seconds');
        });
    }

    private function dimensions(Blueprint $table): void
    {
        $table->string('kind', 16);
        $table->string('source', 32);
        $table->string('status', 24);
        $table->uuid('owner_id')->nullable();
        $table->uuid('flow_id')->nullable();
        $table->string('module')->nullable();
        $table->string('operation')->nullable();
        $table->string('service')->nullable();
        $table->string('error_code', 48)->nullable();
        $table->integer('http_code')->nullable();
        $table->bigInteger('duration_ms')->default(0);
        $table->bigInteger('wait_ms')->default(0);
        $table->bigInteger('api_calls')->default(0);
        $table->bigInteger('tokens')->default(0);
        $table->bigInteger('cost_micros')->nullable();
    }

    public function down(): void
    {
        Schema::dropIfExists('metric_samples');
        Schema::dropIfExists('metric_workers');
        Schema::dropIfExists('metric_rollups');
        Schema::dropIfExists('metric_events');
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->dropIndex(['metrics_rolled_at', 'created_at']);
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn(['duration_ms', 'metrics_rolled_at']);
        });
    }
};
