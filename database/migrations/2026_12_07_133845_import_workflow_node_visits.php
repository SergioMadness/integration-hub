<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        DB::table('workflow_runs')->whereIn('status', ['success', 'failed'])
            ->select(['id', 'steps', 'created_at', 'updated_at'])
            ->chunkById(100, function (Collection $runs): void {
                foreach ($runs as $run) {
                    $visits = [];
                    foreach (json_decode($run->steps, true, flags: JSON_THROW_ON_ERROR) as $step) {
                        $visits[] = [
                            'run_id' => $run->id, 'node_id' => $step['id'],
                            'started_at' => $run->created_at, 'finished_at' => $run->updated_at,
                        ];
                    }
                    if ($visits) {
                        DB::table('workflow_node_visits')->insertOrIgnore($visits);
                    }
                }
            });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Imported and live visits share the table owned by its creating migration.
    }
};
