<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;

return new class extends Migration
{
    public function up(): void
    {
        Flow::withTrashed()->select('id')->chunkById(100, function ($flows): void {
            foreach ($flows as $row) {
                DB::transaction(function () use ($row): void {
                    $flow = Flow::withTrashed()->lockForUpdate()->findOrFail($row->id);
                    $nodes = $flow->data ?? [];
                    foreach ($nodes as $id => &$node) {
                        if (! isset($node['subsystem']) || Str::isUuid($node['subsystem'])) {
                            continue;
                        }
                        $mapping = $node['_mapping'] ?? [];
                        $config = new ProcessOptions([
                            'name' => $id, 'subsystem_id' => $node['subsystem'],
                            'mapping' => $mapping ?: array_fill_keys(($node['prev'] ?? []) ?: ['original'], ''),
                            'options' => $node['_process_options'] ?? [],
                        ]);
                        $config->owner_id = $flow->owner_id;
                        $config->flow_id = $flow->id;
                        $config->save();
                        $node['subsystem'] = $config->id;
                        $node['_auto_mapping'] = ! $mapping;
                        $node['next'] ??= [];
                        $node['prev'] ??= [];
                        $node['condition'] ??= [];
                        unset($node['_mapping'], $node['_process_options']);
                    }
                    unset($node);
                    if ($flow->data !== $nodes) {
                        $flow->data = $nodes;
                        $flow->save();
                    }
                });
            }
        });
    }
};
