<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->string('failed_node_id', 120)->nullable();
            $table->index(['flow_id', 'status', 'failed_node_id']);
        });

        DB::table('workflow_runs')->where('status', 'failed')->select(['id', 'steps'])
            ->chunkById(500, function (Collection $runs): void {
                $byNode = [];
                foreach ($runs as $run) {
                    $step = Arr::last(json_decode($run->steps, true, flags: JSON_THROW_ON_ERROR));
                    if (isset($step['id'], $step['error'])) {
                        $byNode[$step['id']][] = $run->id;
                    }
                }
                foreach ($byNode as $nodeId => $runIds) {
                    DB::table('workflow_runs')->whereIn('id', $runIds)->update(['failed_node_id' => (string) $nodeId]);
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('workflow_runs', function (Blueprint $table): void {
            $table->dropIndex(['flow_id', 'status', 'failed_node_id']);
            $table->dropColumn('failed_node_id');
        });
    }
};
