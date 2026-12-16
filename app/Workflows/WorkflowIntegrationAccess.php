<?php

namespace App\Workflows;

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use professionalweb\IntegrationHub\Amocrm\AmocrmOperation;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\GoogleDocs\GoogleDocsOperation;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Messenger\SlackOperation;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;
use professionalweb\IntegrationHub\YandexMetrika\MetrikaOperation;

class WorkflowIntegrationAccess
{
    private const LOCAL = ['start', 'condition', 'set-fields', 'workflow-audit', 'default-values', 'mapper', 'value-mapper', 'get-value-map', 'pair-exists', 'execute-code', 'run-workflow', ConversationContext::READ, ConversationContext::SAVE];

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
                    $kind = self::connectionKind($type, $options);
                    if ($kind !== null) {
                        $connectionId = $options['connection_id'];
                        if (! isset($checked[$connectionId])) {
                            $connection = ExternalConnection::forStep($connectionId, $flow->owner_id, $kind);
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
        return in_array($type, self::LOCAL, true)
            || (filled($options['connection_id'] ?? null) && self::connectionKind($type, $options) !== null);
    }

    public static function connectionKind(string $type, array $options): ?string
    {
        if (enum_exists(GoogleDocsOperation::class) && GoogleDocsOperation::tryFrom($type) !== null) {
            return 'google-docs';
        }
        if (self::isSlackOperation($type)) {
            return 'slack';
        }
        if (enum_exists(AmocrmOperation::class) && AmocrmOperation::tryFrom($type) !== null) {
            return 'amocrm';
        }
        if (enum_exists(MetrikaOperation::class) && MetrikaOperation::tryFrom($type) !== null) {
            return 'yandex-metrika';
        }

        return match ($type) {
            'jira-search-escalation', 'jira-issue-types', 'jira-create-fields', 'jira-create-issue', 'jira-attach-files' => 'jira',
            'mcp-call-tool' => 'mcp',
            'send-data' => filled($options['connection_id'] ?? null) ? 'http' : null,
            default => null,
        };
    }

    public static function isSlackOperation(string $type): bool
    {
        // A detached messenger worker publishes its operations to the hub's deployment catalog.
        return str_starts_with($type, 'slack-') && (config('deployment.enabled')
            ? isset(config('deployment.operations')[$type])
            : enum_exists(SlackOperation::class) && SlackOperation::tryFrom($type) !== null);
    }
}
