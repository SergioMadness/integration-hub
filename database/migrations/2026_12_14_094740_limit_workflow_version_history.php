<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('workflow_versions')->whereExists(function (Builder $query): void {
            $query->selectRaw('1')->from('flow')
                ->whereColumn('flow.id', 'workflow_versions.flow_id')
                ->whereRaw('workflow_versions.version <= flow.published_version - CASE WHEN flow.draft_definition IS NULL THEN 10 ELSE 9 END');
        })->delete();
    }

    public function down(): void
    {
        // Pruned snapshots cannot be reconstructed from the current workflow.
    }
};
