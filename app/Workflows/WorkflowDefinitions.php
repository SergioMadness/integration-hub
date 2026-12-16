<?php

namespace App\Workflows;

use App\Models\User;
use App\Workflows\Imports\ImportedWorkflow;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\Code\CodeOptions;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Models\SubsystemOptions;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Services\SubsystemPool;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\SendData\Services\ConnectedRequest;
use RuntimeException;

class WorkflowDefinitions
{
    private const PERSONAL_OPTIONS = ['connection_id', 'flow_id', 'bot-token', 'hook', 'apikey', 'api-key'];

    public function __construct(private readonly SubsystemPool $pool) {}

    public function catalog(): array
    {
        $catalog = [];
        foreach (['start' => 'Входные данные', 'condition' => 'Условие', 'set-fields' => 'Задать поля', 'workflow-audit' => 'Записать результат проверки', 'run-workflow' => 'Подпроцесс'] as $id => $name) {
            $catalog[$id] = [
                'id' => $id, 'name' => $name, 'module' => ['id' => 'workflow', 'name' => 'Управление процессом'],
                'options' => [], 'available_fields' => [], 'out_fields' => [],
            ];
        }
        $catalog['workflow-audit']['available_fields'] = ['record' => 'Запись в историю запуска'];
        $catalog['set-fields']['options'] = [
            'keep_input' => ['name' => 'Сохранить остальные входные поля', 'type' => 'boolean'],
            'sources' => ['name' => 'Поля результата и пути к значениям на входе', 'type' => 'array'],
            'values' => ['name' => 'Постоянные значения полей', 'type' => 'array'],
        ];
        $catalog['run-workflow']['options'] = [
            'flow_id' => ['name' => 'Дочерний процесс', 'type' => 'select', 'choices' => [], 'placeholder' => 'Выберите процесс'],
            'for_each' => ['name' => 'Для каждого элемента списка', 'type' => 'boolean'],
            'result_path' => ['name' => 'Поле результата каждой итерации', 'type' => 'string', 'placeholder' => 'Весь результат'],
            'on_item_error' => ['name' => 'При ошибке элемента', 'type' => 'select', 'default' => 'stop', 'choices' => [
                'stop' => 'Остановить обработку',
                'continue' => 'Оставить null и продолжить',
                'skip' => 'Пропустить результат',
            ]],
        ];
        foreach ([ConversationContext::READ => 'Прочитать контекст', ConversationContext::SAVE => 'Сохранить контекст'] as $id => $name) {
            $catalog[$id] = [
                'id' => $id, 'name' => $name, 'module' => ['id' => 'conversation', 'name' => 'Контекст диалога'],
                'options' => [], 'available_fields' => $id === ConversationContext::SAVE ? ['state' => 'Сохраняемые поля'] : [],
                'out_fields' => ['state' => 'Состояние диалога'],
            ];
        }
        $catalog[ConversationContext::SAVE]['options']['checkpoint'] = ['type' => 'boolean', 'name' => 'Зафиксировать состояние до следующего шага'];
        $path = config('deployment.enabled') ? config('deployment.catalog_path') : null;
        $operations = $path ? File::json($path, JSON_THROW_ON_ERROR) : $this->installedOperations();

        return $catalog + $this->selectedOperations($operations);
    }

    /** Read provider metadata directly, including on the migration image before the shared catalog exists. */
    public function installedOperations(): array
    {
        $catalog = [];
        foreach ($this->pool->getAll() as $item) {
            $schema = $item['options'];
            $id = $item['subsystemId'];
            $catalog[$id] = [
                'id' => $id,
                'name' => match ($id) {
                    'telegram-send' => 'Вызвать метод Telegram Bot API',
                    'mapper' => 'Заменить значения полей',
                    'default-values' => 'Заполнить пустые поля',
                    default => Lang::get($item['name'], [], 'ru'),
                },
                'module' => $this->moduleFor($schema),
                'options' => $id === 'telegram-send'
                    ? $schema->getOptions() + [
                        'method' => ['name' => 'Метод Bot API', 'type' => 'string'],
                        'chat_id' => ['name' => 'Получатель (chat_id)', 'type' => 'string'],
                        'message_template' => ['name' => 'Шаблон сообщения (HTML)', 'type' => 'textarea', 'placeholder' => '<b>Заказ {{номер}}</b>'],
                    ]
                    : $schema->getOptions(),
                'available_fields' => $schema->getAvailableFields(),
                'out_fields' => $schema->getAvailableOutFields(),
            ];
        }

        return $catalog;
    }

    public function selectedOperations(array $operations): array
    {
        if (! config('deployment.enabled')) {
            return $operations;
        }
        $selected = config('deployment.operations');
        $missing = array_diff_key($selected, $operations);
        if ($missing !== []) {
            throw new RuntimeException('В каталоге установки отсутствуют операции: '.implode(', ', array_keys($missing)));
        }

        return array_intersect_key($operations, $selected);
    }

    /** @return array{id: string, name: string} */
    private function moduleFor(SubsystemOptions $schema): array
    {
        // Hub packages put all their option schemas under <vendor>\IntegrationHub\<module>.
        $namespace = Str::beforeLast($schema::class, '\\');
        $module = str_contains($namespace, '\\IntegrationHub\\')
            ? Str::before(Str::after($namespace, '\\IntegrationHub\\'), '\\')
            : class_basename(Str::before($namespace, '\\Models'));
        $module = Str::after($module, 'IntegrationHub');

        return [
            'id' => Str::kebab($module),
            'name' => match ($module) {
                'Ai' => 'Искусственный интеллект',
                'Code' => 'Пользовательский код',
                'Mcp' => 'Инструменты MCP',
                'Messenger' => 'Мессенджеры',
                'Amocrm' => 'amoCRM',
                'YandexMetrika' => 'Яндекс.Метрика',
                'GoogleDocs' => 'Google Документы',
                'Bitrix24' => 'Битрикс24',
                'SendData' => 'HTTP-запросы',
                'Mapper' => 'Преобразование значений',
                'DefaultValues' => 'Значения по умолчанию',
                'ValueMapper' => 'Справочники значений',
                default => $module,
            },
        ];
    }

    public function templateCatalog(): array
    {
        $catalog = $this->catalog();
        foreach ($catalog as &$block) {
            $block['options'] = array_diff_key($block['options'], array_flip(self::PERSONAL_OPTIONS));
            foreach ($block['options'] as &$option) {
                if (in_array($option['type'] ?? '', ['amocrm-pipeline', 'amocrm-stage'], true)) {
                    $option['type'] = 'integer';
                }
            }
            unset($option);
        }
        if (isset($catalog['mcp-call-tool'])) {
            $catalog['mcp-call-tool']['options']['tool']['type'] = 'string';
        }

        return $catalog;
    }

    public function graph(array $definition, ?string $owner = null, bool $forTemplate = false, bool $allowUnbound = false, bool $draft = false): WorkflowGraph
    {
        $catalog = $this->catalog();
        $graph = new WorkflowGraph($definition);
        foreach ($graph->nodes as $id => $node) {
            $type = $node['subsystem'];
            if ($type === ImportedWorkflow::PLACEHOLDER || isset($node['_ui']['importReview'])) {
                if (! $draft) {
                    WorkflowGraph::invalid('Завершите настройку импортированного блока «'.($node['_ui']['label'] ?? $id).'».');
                }
                if ($type === ImportedWorkflow::PLACEHOLDER) {
                    continue;
                }
            }
            if (! isset($catalog[$type])) {
                WorkflowGraph::invalid("Для блока «{$id}» недоступен модуль «{$type}».");
            }
            if ($type === 'start' && $id !== $graph->start) {
                WorkflowGraph::invalid('Блок входных данных должен находиться в начале схемы.');
            }
            $options = $node['_process_options'] ?? [];
            $mapping = $node['_mapping'] ?? [];
            if (! is_array($options) || ! is_array($mapping)) {
                WorkflowGraph::invalid("Проверьте настройки блока «{$id}».");
            }
            if ($forTemplate && array_any(self::PERSONAL_OPTIONS, fn (string $key): bool => filled($options[$key] ?? null))) {
                WorkflowGraph::invalid("В блоке «{$id}» реквизиты, подключения и дочерние процессы выбираются в личной копии.");
            }
            if ($type === 'run-workflow') {
                if (! $forTemplate && ! Str::isUuid($options['flow_id'] ?? null)) {
                    WorkflowGraph::invalid("Выберите дочерний процесс для блока «{$id}».");
                }
                if (! is_bool($options['for_each'] ?? false)
                    || ! in_array($options['on_item_error'] ?? 'stop', array_keys($catalog[$type]['options']['on_item_error']['choices']), true)) {
                    WorkflowGraph::invalid("Проверьте режим вызова подпроцесса в блоке «{$id}».");
                }
                $path = $options['result_path'] ?? '';
                if ($path !== '' && ! WorkflowGraph::fieldPath($path)) {
                    WorkflowGraph::invalid("Укажите корректный путь к результату подпроцесса в блоке «{$id}».");
                }
            }
            if ($type === 'telegram-send' && isset($options['message_template']) && ! is_string($options['message_template'])) {
                WorkflowGraph::invalid("Шаблон сообщения блока «{$id}» должен быть текстом.");
            }
            if ($type === 'execute-code') {
                try {
                    CodeOptions::validate($options);
                } catch (\DomainException $exception) {
                    WorkflowGraph::invalid("Блок «{$id}». ".$exception->getMessage());
                }
            }
            $kind = WorkflowIntegrationAccess::connectionKind($type, $options);
            if (! $forTemplate && $kind !== null && ! ($allowUnbound && blank($options['connection_id'] ?? null))) {
                try {
                    $connection = ExternalConnection::forStep($options['connection_id'] ?? null, $owner, $kind);
                    if ($type === 'send-data') {
                        ConnectedRequest::url($connection, $options['path'] ?? '');
                    } elseif ($type === 'mcp-call-tool' && (! is_string($options['tool'] ?? null) || trim($options['tool']) === '')) {
                        WorkflowGraph::invalid("Выберите инструмент MCP для блока «{$id}».");
                    }
                } catch (\DomainException $exception) {
                    WorkflowGraph::invalid("Блок «{$id}». ".$exception->getMessage());
                }
            }
            foreach ($catalog[$type]['options'] as $key => $spec) {
                if (isset($options[$key]) && in_array($spec['type'] ?? '', ['list', 'array'], true) && ! is_array($options[$key])) {
                    WorkflowGraph::invalid("Параметр «{$key}» блока «{$id}» должен содержать объект или массив JSON.");
                }
            }
            foreach ($mapping as $source => $destination) {
                if (! WorkflowGraph::fieldPath($source) || ! array_all((array) $destination, fn ($path): bool => $path === '' || WorkflowGraph::fieldPath($path))
                    || (! is_string($destination) && (! is_array($destination) || ! array_is_list($destination)))) {
                    WorkflowGraph::invalid("Укажите пути полей в сопоставлении блока «{$id}».");
                }
            }
            if ($type === 'set-fields') {
                foreach ($options['sources'] ?? [] as $field => $source) {
                    if (! WorkflowGraph::fieldPath($field) || ! WorkflowGraph::fieldPath($source)) {
                        WorkflowGraph::invalid("Проверьте пути копируемых полей в блоке «{$id}».");
                    }
                }
                foreach (array_keys($options['values'] ?? []) as $field) {
                    if (! WorkflowGraph::fieldPath($field)) {
                        WorkflowGraph::invalid("Проверьте имена полей в блоке «{$id}».");
                    }
                }
            }
        }

        return $graph;
    }

    /** Hydrate both UUID-based configurations and early editor drafts with inline options. */
    public function forEditor(Flow $flow): array
    {
        $nodes = $flow->data ?? [];
        $ids = array_filter(array_column($nodes, 'subsystem'), fn ($id): bool => is_string($id) && Str::isUuid($id));
        $options = ProcessOptions::where('owner_id', $flow->owner_id)->whereIn('id', $ids)->get()->keyBy('id');
        foreach ($nodes as &$node) {
            $config = $options->get($node['subsystem'] ?? '');
            if ($config) {
                $node['subsystem'] = $config->subsystem_id;
                $node['_process_options'] = $config->options;
                $node['_mapping'] = ($node['_auto_mapping'] ?? false) ? [] : $config->mapping;
            }
        }

        return $nodes;
    }

    /** Write the executor's UUID-based representation while the publication holds the flow lock. */
    public function writePublished(Flow $flow, WorkflowGraph $graph, array $attributes): void
    {
        $this->validateLinks($graph, $flow->owner_id, $flow->id);
        $existing = ProcessOptions::where('flow_id', $flow->id)->where('owner_id', $flow->owner_id)->get()->keyBy('id');
        $stored = [];
        $used = [];
        foreach ($graph->nodes as $id => $node) {
            $config = $existing->get($flow->data[$id]['subsystem'] ?? '') ?? new ProcessOptions;
            $config->incrementing = false;
            $config->owner_id = $flow->owner_id;
            $config->flow_id = $flow->id;
            $mapping = $node['_mapping'] ?? [];
            $config->fill([
                'subsystem_id' => $node['subsystem'],
                'name' => $id,
                'options' => $node['_process_options'] ?? [],
                'mapping' => $mapping ?: array_fill_keys($node['prev'] ?: ['original'], ''),
            ])->save();
            $used[] = $config->id;
            $stored[$id] = [
                'id' => $id, 'subsystem' => $config->id, 'next' => $node['next'], 'prev' => $node['prev'],
                'condition' => $node['condition'], '_auto_mapping' => ! $mapping,
                '_ui' => $node['_ui'] ?? null,
            ];
        }
        $flow->fill($attributes + ['data' => $stored]);
        ProcessOptions::where('flow_id', $flow->id)->whereNotIn('id', $used)->delete();
    }

    public function validateLinks(WorkflowGraph $graph, string $owner, ?string $flowId = null): void
    {
        $targets = $this->linkedFlowIds($graph->nodes);
        if ($targets === []) {
            return;
        }
        if ($flowId !== null) {
            // Serialize link edits so concurrent saves cannot each introduce half of a cycle.
            User::where('uuid', $owner)->lockForUpdate()->firstOrFail();
        }
        $seen = [];
        $direct = true;
        while ($targets !== []) {
            if ($flowId !== null && in_array($flowId, $targets, true)) {
                WorkflowGraph::invalid('Связь создаёт цикл вызовов процессов.');
            }
            $flows = Flow::where('owner_id', $owner)->whereIn('id', $targets)->get(['id', 'owner_id', 'data']);
            if ($direct && count($targets) !== $flows->count()) {
                WorkflowGraph::invalid('Выберите доступный дочерний процесс.');
            }
            if ($flowId === null) {
                return;
            }
            $seen = array_merge($seen, $targets);
            $targets = [];
            foreach ($flows as $flow) {
                $targets = array_merge($targets, $this->linkedFlowIds($this->forEditor($flow)));
            }
            $targets = array_values(array_diff(array_unique($targets), $seen));
            $direct = false;
        }
    }

    private function linkedFlowIds(array $nodes): array
    {
        $ids = [];
        foreach ($nodes as $node) {
            $id = $node['_process_options']['flow_id'] ?? null;
            if (($node['subsystem'] ?? null) === 'run-workflow' && Str::isUuid($id)) {
                $ids[] = strtolower($id);
            }
        }

        return array_unique($ids);
    }
}
