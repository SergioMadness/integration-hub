<?php

namespace App\Workflows;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

class WorkflowPublications
{
    public function __construct(private readonly WorkflowDefinitions $definitions) {}

    /** @return array{nodes: array, name: string, is_active: bool, is_default: bool} */
    public function editing(Flow $flow): array
    {
        if ($flow->draft_definition !== null) {
            return $this->decode($flow->draft_definition);
        }

        return $this->published($flow);
    }

    public function save(Flow $flow, array $nodes, array $attributes, bool $publish, ?int $expectedRevision): Flow
    {
        return DB::transaction(function () use ($flow, $nodes, $attributes, $publish, $expectedRevision): Flow {
            if ($flow->exists) {
                $flow = $this->lock($flow->owner_id, $flow->id, $expectedRevision);
            } else {
                $flow->incrementing = false;
                $flow->forceFill(['name' => $attributes['name'], 'data' => [], 'is_active' => false,
                    'is_default' => false, 'published_version' => 0, 'editor_revision' => 0])->save();
            }
            $graph = $this->definitions->graph($nodes, $flow->owner_id);
            if ($publish) {
                $this->publish($flow, $graph, $attributes);
                $flow->draft_definition = null;
            } else {
                $this->definitions->validateLinks($graph, $flow->owner_id, $flow->id);
                $flow->draft_definition = $this->encode(['nodes' => $graph->nodes] + $attributes);
                if (! $flow->published_version) {
                    $flow->name = $attributes['name'];
                }
            }
            $flow->editor_revision++;
            $flow->save();

            return $flow;
        });
    }

    public function restore(string $owner, string $flowId, int $version, int $expectedRevision): void
    {
        DB::transaction(function () use ($owner, $flowId, $version, $expectedRevision): void {
            $flow = $this->lock($owner, $flowId, $expectedRevision);
            abort_unless($version < $flow->published_version, 409, 'Выберите предыдущую версию.');
            $stored = DB::table('workflow_versions')->where('flow_id', $flowId)->where('version', $version)->firstOrFail();
            $definition = $this->decode($stored->definition);
            $graph = $this->definitions->graph($definition['nodes'], $owner);
            unset($definition['nodes']);
            $this->publish($flow, $graph, $definition, $version);
            $flow->editor_revision++;
            $flow->save();
        });
    }

    private function lock(string $owner, string $flowId, ?int $expectedRevision): Flow
    {
        $flow = Flow::where('owner_id', $owner)->lockForUpdate()->findOrFail($flowId);
        abort_if($expectedRevision !== null && (int) $flow->editor_revision !== $expectedRevision,
            409, 'Процесс изменился. Обновите редактор и проверьте изменения.');

        return $flow;
    }

    private function publish(Flow $flow, WorkflowGraph $graph, array $attributes, ?int $restoredFrom = null): void
    {
        // Snapshot an existing installation's live definition before the first edit can replace its options.
        if ((int) $flow->published_version === 1 && ! DB::table('workflow_versions')->where('flow_id', $flow->id)->exists()) {
            $this->archive($flow);
        }
        $this->definitions->writePublished($flow, $graph, $attributes);
        $flow->published_version++;
        $this->archive($flow, now(), $restoredFrom);
    }

    private function archive(Flow $flow, ?\DateTimeInterface $publishedAt = null, ?int $restoredFrom = null): void
    {
        DB::table('workflow_versions')->insert([
            'flow_id' => $flow->id, 'version' => $flow->published_version,
            'definition' => $this->encode($this->published($flow)),
            'published_at' => $publishedAt, 'restored_from' => $restoredFrom,
        ]);
    }

    private function published(Flow $flow): array
    {
        return ['nodes' => $this->definitions->forEditor($flow), 'name' => $flow->name,
            'is_active' => (bool) $flow->is_active, 'is_default' => (bool) $flow->is_default];
    }

    private function encode(array $definition): string
    {
        return Crypt::encryptString(json_encode($definition, JSON_THROW_ON_ERROR));
    }

    private function decode(string $definition): array
    {
        return json_decode(Crypt::decryptString($definition), true, flags: JSON_THROW_ON_ERROR);
    }
}
