<?php

namespace App\Workflows;

use App\Billing\UsageMeter;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\McpServer\Interfaces\WorkflowHost;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;

final readonly class McpWorkflows implements WorkflowHost
{
    public function __construct(
        private WorkflowDefinitions $definitions,
        private WorkflowPublications $publications,
        private WorkflowRunner $runner,
        private WorkflowIntegrationAccess $access,
    ) {}

    public function catalog(): array
    {
        return $this->definitions->catalog();
    }

    public function scheduleRules(): array
    {
        return WorkflowSchedule::rules();
    }

    public function editing(Flow $flow, ?int $version = null): array
    {
        return $this->publications->editing($flow, $version);
    }

    public function save(Flow $flow, array $nodes, array $attributes, bool $publish, ?int $revision): Flow
    {
        return $this->publications->save($flow, $nodes, $attributes, $publish, $revision);
    }

    public function restore(string $owner, string $id, int $version, int $revision): void
    {
        $this->publications->restore($owner, $id, $version, $revision);
    }

    public function graph(string $owner, ?Flow $flow, array $nodes, bool $preview): WorkflowGraph
    {
        $graph = $this->definitions->graph($nodes, $owner, allowUnbound: $preview);
        if (! $preview && ! empty($graph->nodes['start']['_ui']['operator_chat'])) {
            $graph = new WorkflowGraph(EscalationWorkflow::bindPublication($graph->nodes, $owner));
        }
        DB::transaction(fn () => $this->definitions->validateLinks($graph, $owner, $flow?->id));
        if (! $preview) {
            $flow ??= new Flow;
            $flow->owner_id = $owner;
            $this->access->authorizeGraph($flow, $graph);
        }

        return $graph;
    }

    public function preview(string $owner, WorkflowGraph $graph, array $input, array $samples): array
    {
        $meter = UsageMeter::begin($owner, 'preview');
        try {
            $result = $this->runner->run($graph, $input, true, $samples, false, $meter);

            return $result;
        } finally {
            $meter->finish($result['status'] ?? 'failed');
        }
    }

    public function run(string $owner, string $id, array $input, ?string $key): array
    {
        $flows = Flow::where('owner_id', $owner)->whereKey($id)->where('published_version', '>', 0);
        $delivery = $key === null ? null : new WebhookDelivery('mcp:'.$key, 'mcp:'.json_encode($input, JSON_THROW_ON_ERROR));

        return $this->runner->runSaved($flows, $input, 'mcp', $delivery);
    }
}
