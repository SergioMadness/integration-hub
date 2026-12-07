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
        DB::table('workflow_runs as runs')->join('flow', 'flow.id', '=', 'runs.flow_id')
            ->whereNotNull('flow.owner_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('billing_usage')->whereColumn('billing_usage.id', 'runs.id'))
            ->select(['runs.*', 'flow.owner_id'])
            ->chunkById(250, function (Collection $runs): void {
                $rows = $runs->map(fn ($run): array => [
                    'id' => $run->id, 'flow_id' => $run->flow_id, 'owner_id' => $run->owner_id,
                    'source' => $run->source, 'status' => $run->status,
                    'steps' => count(json_decode($run->steps, true, flags: JSON_THROW_ON_ERROR)),
                    'created_at' => $run->created_at, 'updated_at' => $run->updated_at,
                ]);
                DB::table('billing_usage')->insertOrIgnore($rows->all());
            }, 'runs.id', 'id');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Historical and live usage share a ledger. Its creating migration owns its removal.
    }
};
