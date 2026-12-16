<?php

namespace App\Workflows;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;

class WorkflowPublications
{
    public const VERSION_LIMIT = 10;

    public function __construct(private readonly WorkflowDefinitions $definitions) {}

    /** @return array{nodes: array, name: string, is_active: bool, is_default: bool, schedule_cron?: ?string, schedule_timezone?: ?string} */
    public function editing(Flow $flow, ?int $version = null): array
    {
        return $this->selectedDefinition($flow, $version) ?? $this->published($flow);
    }

    /** @return list<string> */
    public function editorNodeIds(Flow $flow, ?int $version): array
    {
        return array_keys($this->selectedDefinition($flow, $version)['nodes'] ?? $flow->data ?? []);
    }

    public function save(
        Flow $flow,
        array $nodes,
        array $attributes,
        bool $publish,
        ?int $expectedRevision,
        ?int $sourceVersion = null,
        bool $replaceDraft = false,
    ): Flow {
        return DB::transaction(function () use ($flow, $nodes, $attributes, $publish, $expectedRevision, $sourceVersion, $replaceDraft): Flow {
            if ($flow->exists) {
                $flow = $this->lock($flow->owner_id, $flow->id, $expectedRevision);
                if ($sourceVersion !== null && $sourceVersion !== (int) $flow->published_version) {
                    abort_unless($this->snapshot($flow, $sourceVersion)->exists(), 404);
                }
                if ($sourceVersion !== null && $flow->draft_definition !== null && ! $replaceDraft) {
                    throw ValidationException::withMessages(['replace_draft' => 'Подтвердите замену текущего черновика.']);
                }
            } else {
                $flow->incrementing = false;
                $flow->forceFill(['name' => $attributes['name'], 'data' => [], 'is_active' => false,
                    'is_default' => false, 'published_version' => 0, 'editor_revision' => 0])->save();
            }
            $graph = $this->definitions->graph($nodes, $flow->owner_id, allowUnbound: ! $publish, draft: ! $publish);
            if ($publish) {
                if (! empty($graph->nodes['start']['_ui']['operator_chat'])) {
                    $graph = new WorkflowGraph(EscalationWorkflow::bindPublication($graph->nodes, $flow->owner_id));
                }
                $this->publish($flow, $graph, $attributes);
                $flow->draft_definition = null;
            } else {
                $this->definitions->validateLinks($graph, $flow->owner_id, $flow->id);
                $flow->draft_definition = $this->encode(['nodes' => $graph->nodes] + $attributes);
                if (! $flow->published_version) {
                    $flow->name = $attributes['name'];
                }
            }
            $this->saveRevision($flow);

            return $flow;
        });
    }

    public function restore(string $owner, string $flowId, int $version, int $expectedRevision): int
    {
        return DB::transaction(function () use ($owner, $flowId, $version, $expectedRevision): int {
            $flow = $this->lock($owner, $flowId, $expectedRevision);
            abort_unless($version < $flow->published_version, 409, 'Выберите предыдущую версию.');
            $definition = $this->editing($flow, $version);
            $graph = $this->definitions->graph($definition['nodes'], $owner);
            unset($definition['nodes']);
            $this->publish($flow, $graph, $definition, $version);
            $this->saveRevision($flow);

            return $flow->published_version;
        });
    }

    /** The current publication lives on the flow itself. Only drafts and older versions need decryption. */
    private function selectedDefinition(Flow $flow, ?int $version): ?array
    {
        if ($version === null) {
            return $flow->draft_definition === null ? null : $this->decode($flow->draft_definition);
        }
        if ($version > 0 && $version === (int) $flow->published_version) {
            return null;
        }

        return $this->decode($this->snapshot($flow, $version)->firstOrFail(['definition'])->definition);
    }

    private function snapshot(Flow $flow, int $version): Builder
    {
        abort_unless($version > 0 && $version < $flow->published_version, 404);

        return DB::table('workflow_versions')->where('flow_id', $flow->id)->where('version', $version);
    }

    private function saveRevision(Flow $flow): void
    {
        $flow->editor_revision++;
        $flow->save();

        $keep = self::VERSION_LIMIT - (int) ($flow->draft_definition !== null);
        if ($flow->published_version > $keep) {
            DB::table('workflow_versions')->where('flow_id', $flow->id)
                ->where('version', '<=', $flow->published_version - $keep)->delete();
        }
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
        $flow->schedule_cron = $attributes['schedule_cron'] ?? null;
        $flow->schedule_timezone = $attributes['schedule_timezone'] ?? null;
        unset($attributes['schedule_cron'], $attributes['schedule_timezone']);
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
            'is_active' => (bool) $flow->is_active, 'is_default' => (bool) $flow->is_default,
            'schedule_cron' => $flow->schedule_cron, 'schedule_timezone' => $flow->schedule_timezone];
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
