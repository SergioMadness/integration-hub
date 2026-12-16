<?php

namespace App\Workflows;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;
use Ramsey\Uuid\Uuid;

final class EscalationWorkflow
{
    private const TOOLS = [
        'get_player_info' => 'h_player',
        'check_deposits' => 'h_dep',
        'check_withdrawals' => 'h_wd',
        'get_transaction_info' => 'h_tx',
    ];

    public function install(User $owner, array $bindings, bool $publish): Flow
    {
        return DB::transaction(function () use ($owner, $bindings, $publish) {
            User::whereKey($owner->getKey())->lockForUpdate()->firstOrFail();
            $id = (string) Uuid::uuid5($owner->uuid, 'loyalty-jira-escalation');
            $flow = Flow::withTrashed()->lockForUpdate()->find($id);
            while ($flow?->trashed()) {
                $id = (string) Uuid::uuid5($id, 'loyalty-jira-escalation');
                $flow = Flow::withTrashed()->lockForUpdate()->find($id);
            }
            if ($flow?->exists && (! $publish || $flow->published_version)) {
                return $flow;
            }

            $publications = app(WorkflowPublications::class);
            $draft = $flow ? $publications->editing($flow)['nodes'] : null;
            $nodes = $this->definition($owner->uuid, $bindings, $publish, $draft);
            $flow ??= new Flow;
            $flow->id = $id;
            $flow->owner_id = $owner->uuid;
            if ($publish) {
                app(WorkflowIntegrationAccess::class)->authorizeGraph($flow, new WorkflowGraph($nodes));
            }

            return $publications->save($flow, $nodes, [
                'name' => 'Эскалация в Jira', 'is_active' => $publish, 'is_default' => false,
            ], $publish, $flow->exists ? (int) $flow->editor_revision : null);
        });
    }

    public static function bindPublication(array $nodes, string $owner): array
    {
        $jiraIds = [];
        $attachment = $nodes['it_attach'] ?? null;
        $steps = $nodes;
        if (($attachment['subsystem'] ?? null) === 'run-workflow') {
            $child = Flow::where('owner_id', $owner)->where('is_active', true)->find($attachment['_process_options']['flow_id']);
            $childSteps = $child ? app(WorkflowDefinitions::class)->forEditor($child) : [];
            $uploads = array_filter($childSteps, fn (array $step): bool => $step['subsystem'] === 'jira-attach-files');
            if (count($uploads) !== 1) {
                WorkflowGraph::invalid('Выберите активный подпроцесс с одним блоком загрузки вложений Jira.');
            }
            $attachment = reset($uploads);
            $steps = array_merge(array_values($nodes), array_values($childSteps));
        }
        foreach ($steps as $node) {
            $options = $node['_process_options'] ?? [];
            if ($node['subsystem'] === 'send-data' && (! in_array(strtoupper((string) ($options['method'] ?? '')), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)
                || (blank($options['connection_id'] ?? null) && blank($options['url'] ?? null)))) {
                WorkflowGraph::invalid('Настройте HTTP-метод и адрес блока «'.($node['_ui']['label'] ?? $node['id']).'».');
            }
            if (str_starts_with($node['subsystem'], 'jira-') && filled($options['connection_id'] ?? null)) {
                $jiraIds[$options['connection_id']] = true;
            }
        }
        if (count($jiraIds) > 1) {
            WorkflowGraph::invalid('Для поиска, создания задачи и загрузки файлов выберите одно подключение Jira.');
        }
        if ($jiraIds && isset($nodes['settings'], $nodes['it_attach'])) {
            $connection = ExternalConnection::forStep(array_key_first($jiraIds), $owner, 'jira');
            $nodes['settings']['_process_options']['map']['JIRA_BASE_URL'] = $connection->endpoint;
            $hosts = trim($attachment['_process_options']['allowed_hosts'] ?? '');
            if ($hosts === '') {
                WorkflowGraph::invalid('В блоке вложений укажите разрешённые хосты файлов.');
            }
            $nodes['settings']['_process_options']['map']['FILES_ALLOWED_HOSTS'] = $hosts;
        }

        return $nodes;
    }

    public function definition(string $owner, array $bindings, bool $publish, ?array $nodes = null): array
    {
        $required = $publish ? 'required' : 'sometimes';
        Validator::make($bindings, [
            'jira_base_url' => ['sometimes', 'url:https', 'max:2048'],
            'jira_connection' => [$required, 'uuid'],
            'model' => ['sometimes', 'string', 'max:255'],
            'ai_operation' => ['sometimes', 'in:ai-openai,ai-local'],
            'file_hosts' => [$required, 'array', 'list'],
            'file_hosts.*' => ['required', 'string', 'regex:/^(?:[a-z0-9-]+\.)+[a-z]{2,}$/iD'],
            'tools' => [$required, 'array:'.implode(',', array_keys(self::TOOLS))],
            ...collect(array_keys(self::TOOLS))->mapWithKeys(fn ($tool) => ['tools.'.$tool => [$required, 'array:connection_id,method,path,json']])->all(),
            'tools.*.connection_id' => ['required', 'uuid'],
            'tools.*.method' => ['required', 'in:POST,GET'],
            'tools.*.path' => ['nullable', 'string', 'max:2048'],
            'tools.*.json' => ['sometimes', 'boolean'],
        ])->validate();
        $nodes ??= File::json(resource_path('workflows/jira-escalation.json'), JSON_THROW_ON_ERROR);
        $jira = isset($bindings['jira_connection']) ? ExternalConnection::forStep($bindings['jira_connection'], $owner, 'jira') : null;
        $hosts = implode(',', $bindings['file_hosts'] ?? []);
        if (isset($nodes['settings'])) {
            $nodes['settings']['_process_options']['map']['JIRA_BASE_URL'] = $jira?->endpoint ?? ($bindings['jira_base_url'] ?? '');
            $nodes['settings']['_process_options']['map']['FILES_ALLOWED_HOSTS'] = $hosts;
        }
        foreach ($nodes as &$node) {
            if (str_starts_with($node['subsystem'], 'jira-') && $jira) {
                $node['_process_options']['connection_id'] = $jira->id;
            }
            if ($node['subsystem'] === 'ai-local') {
                $node['subsystem'] = $bindings['ai_operation'] ?? 'ai-local';
                if (isset($bindings['model'])) {
                    $node['_process_options']['model'] = $bindings['model'];
                }
            }
        }
        unset($node);
        if (($nodes['it_attach']['subsystem'] ?? null) === 'jira-attach-files') {
            $nodes['it_attach']['_process_options']['allowed_hosts'] = $hosts;
        }
        foreach (self::TOOLS as $name => $id) {
            if (isset($bindings['tools'][$name]) && ($nodes[$id]['subsystem'] ?? null) === 'send-data') {
                $nodes[$id]['_process_options'] = $bindings['tools'][$name] + ['json' => true];
            }
        }

        return $nodes;
    }
}
