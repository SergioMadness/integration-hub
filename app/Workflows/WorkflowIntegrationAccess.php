<?php

namespace App\Workflows;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use professionalweb\IntegrationHub\Code\CodeOptions;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Mcp\McpOptions;

class WorkflowIntegrationAccess
{
    private const LOCAL = ['start', 'condition', 'default-values', 'mapper', 'value-mapper', 'get-value-map', 'pair-exists', CodeOptions::ID, 'run-workflow'];

    public function __construct(private readonly WorkflowDefinitions $definitions) {}

    public function authorizeGraph(Flow $flow, WorkflowGraph $graph): void
    {
        $operator = in_array($flow->owner_id, config('workflows.integration_operators'), true);
        $gate = Gate::forUser(User::where('uuid', $flow->owner_id)->firstOrFail());
        $checked = [];
        $seen = [$flow->id => true];
        $definitions = [$graph->nodes];
        while ($definitions !== []) {
            $children = [];
            foreach ($definitions as $nodes) {
                foreach ($nodes as $node) {
                    $type = $node['subsystem'];
                    $options = $node['_process_options'] ?? [];
                    if (self::isPersonalConnection($type, $options)) {
                        $connectionId = $options['connection_id'];
                        if (! isset($checked[$connectionId])) {
                            $connection = ExternalConnection::forStep($connectionId, $flow->owner_id, $type === McpOptions::ID ? 'mcp' : 'http');
                            $gate->authorize('contact-connection', $connection);
                            $checked[$connectionId] = true;
                        }
                    } else {
                        abort_unless($operator || in_array($type, self::LOCAL, true), 403,
                            'Для выполнения блока «'.$node['id'].'» требуется допуск оператора установки.');
                    }
                    if ($type === 'run-workflow') {
                        $id = strtolower($options['flow_id']);
                        if (! isset($seen[$id])) {
                            $children[] = $id;
                            $seen[$id] = true;
                        }
                    }
                }
            }
            $definitions = [];
            if ($children !== []) {
                $flows = Flow::where('owner_id', $flow->owner_id)->where('is_active', true)->whereIn('id', $children)->get();
                foreach ($flows as $child) {
                    $definitions[] = $this->definitions->graph($this->definitions->forEditor($child), $flow->owner_id)->nodes;
                }
            }
        }
    }

    public static function allowsLiveDispatch(string $type, array $options): bool
    {
        return in_array($type, self::LOCAL, true) || self::isPersonalConnection($type, $options);
    }

    private static function isPersonalConnection(string $type, array $options): bool
    {
        return filled($options['connection_id'] ?? null) && in_array($type, ['send-data', McpOptions::ID], true);
    }
}
