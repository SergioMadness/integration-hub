<?php

namespace App\Workflows\Imports;

use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;

final class N8nImport
{
    public function convert(array $document, string $fallback): ImportedWorkflow
    {
        if (array_is_list($document) && count($document) === 1 && is_array($document[0])) {
            $document = $document[0];
        }
        $flow = new ImportedWorkflow(ImportedWorkflow::title($document['name'] ?? null, $fallback));
        $nodes = ImportedWorkflow::nodeList($document['nodes'] ?? null);
        $connections = $document['connections'] ?? null;
        if (! is_array($connections)) {
            ImportedWorkflow::fail('В экспорте n8n отсутствует объект connections.');
        }

        $conditions = [];
        foreach ($nodes as $node) {
            $type = $node['type'] ?? null;
            if ($type === 'n8n-nodes-base.stickyNote') {
                continue;
            }
            $id = $flow->add($node['name'] ?? null, $node['name'] ?? null, $type, $node['position'][0] ?? null, $node['position'][1] ?? null);
            $params = $node['parameters'] ?? [];
            if (! is_array($params)) {
                ImportedWorkflow::fail('Параметры блока n8n должны быть объектом.');
            }
            if (($node['disabled'] ?? false) === true) {
                $flow->operation($id, 'condition');
            } elseif ($type === 'n8n-nodes-base.if') {
                $conditions[$id] = $this->condition($params, $id, $node['name']);
                $flow->operation($id, 'condition');
            } elseif (in_array($type, ['n8n-nodes-base.start', 'n8n-nodes-base.manualTrigger'], true)) {
                $flow->operation($id, 'start');
            } elseif ($type === 'n8n-nodes-base.webhook' || $type === 'n8n-nodes-base.scheduleTrigger') {
                $flow->operation($id, 'start', [], 'Настройте источник запуска в Integration Hub. Адрес webhook и расписание n8n требуют отдельной настройки.');
            } elseif ($type === 'n8n-nodes-base.noOp') {
                $flow->operation($id, 'condition');
            } elseif ($type === 'n8n-nodes-base.httpRequest') {
                $flow->http($id, $params);
            } elseif ($type === 'n8n-nodes-base.set') {
                $this->setFields($flow, $id, $params);
            }
            if (! empty($node['retryOnFail']) || ! empty($node['continueOnFail']) || ! empty($node['alwaysOutputData']) || ! empty($node['executeOnce'])
                || ($node['onError'] ?? 'stopWorkflow') !== 'stopWorkflow') {
                $flow->nodes[$id]['_ui']['importReview'] = 'Проверьте режим выполнения и обработку ошибок этого блока n8n.';
            }
        }

        foreach ($connections as $source => $ports) {
            $from = $flow->id($source);
            if (! is_array($ports) || array_diff(array_keys($ports), ['main']) !== [] || ! is_array($ports['main'] ?? [])) {
                ImportedWorkflow::fail("У блока «{$source}» есть соединения, отличные от main. Их нужно перенести вручную.");
            }
            $branches = $ports['main'] ?? [];
            foreach ($branches as $index => $targets) {
                if ($targets === null || $targets === []) {
                    continue;
                }
                if (! is_array($targets) || ! array_is_list($targets) || count($targets) > 1) {
                    ImportedWorkflow::fail("У выхода блока «{$source}» должно быть одно назначение. Параллельные ветки требуют ручного переноса.");
                }
                if ($index !== 0 && ! ($index === 1 && isset($conditions[$from]) && ! empty($branches[0]))) {
                    ImportedWorkflow::fail("Неподдерживаемый выход блока «{$source}». Для IF подключите выход true, выход false можно оставить свободным.");
                }
                $target = $targets[0];
                if (($target['type'] ?? null) !== 'main' || ($target['index'] ?? null) !== 0) {
                    ImportedWorkflow::fail("Неподдерживаемый вход у связи из блока «{$source}».");
                }
                $flow->connect($from, $flow->id($target['node'] ?? null), $index === 0 ? ($conditions[$from] ?? null) : null);
            }
        }

        return $flow;
    }

    private function setFields(ImportedWorkflow $flow, string $id, array $params): void
    {
        $assignments = $params['assignments']['assignments'] ?? null;
        if (! is_array($assignments) || ! array_is_list($assignments) || ($params['mode'] ?? 'manual') !== 'manual'
            || ! empty($params['options']) || ($params['include'] ?? 'all') !== 'all') {
            return;
        }
        $values = [];
        $sources = [];
        foreach ($assignments as $item) {
            $field = $item['name'] ?? null;
            if (! WorkflowGraph::fieldPath($field) || ctype_digit($field) || ! array_key_exists('value', $item) || isset($sources[$field]) || array_key_exists($field, $values)) {
                return;
            }
            $value = $item['value'];
            if (is_string($value) && str_starts_with($value, '=')) {
                $path = $this->inputPath($value);
                if ($path === null) {
                    return;
                }
                $sources[$field] = $path;
            } elseif (match ($item['type'] ?? 'string') {
                'string' => is_string($value), 'number' => is_float($value) || is_int($value),
                'boolean' => is_bool($value), default => false,
            }) {
                $values[$field] = $value;
            } else {
                return;
            }
        }
        $flow->operation($id, 'set-fields', ['keep_input' => ($params['includeOtherFields'] ?? false) === true, 'values' => $values, 'sources' => $sources]);
    }

    private function inputPath(mixed $expression): ?string
    {
        if (is_string($expression) && preg_match('/^=\{\{\s*\$json\.([\pL_][\pL\pN_]*(?:\.[\pL_][\pL\pN_]*)*)\s*\}\}$/uD', $expression, $matches)
            && WorkflowGraph::fieldPath($matches[1])) {
            return $matches[1];
        }

        return null;
    }

    private function condition(array $params, string $id, string $label): array
    {
        $checks = $params['conditions']['conditions'] ?? null;
        $check = $checks[0] ?? [];
        $field = $this->inputPath($check['leftValue'] ?? null);
        $op = $check['operator']['operation'] ?? '';
        $value = $check['rightValue'] ?? null;
        $operations = ['equals' => '=', 'notEquals' => '!=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<=', 'empty' => 'empty', 'notEmpty' => '!|empty', 'true' => '=', 'false' => '='];
        if (! is_array($checks) || count($checks) !== 1 || $field === null || ! is_string($op) || ! isset($operations[$op])
            || ! in_array($check['operator']['type'] ?? '', ['string', 'number', 'boolean'], true)
            || ($params['conditions']['options']['caseSensitive'] ?? true) === false
            || (! in_array($op, ['true', 'false', 'empty', 'notEmpty'], true) && (! is_scalar($value) || (is_string($value) && str_starts_with($value, '='))))) {
            ImportedWorkflow::fail("В IF «{$label}» поддерживается одно сравнение поля \$json с постоянным значением с учётом регистра.");
        }

        return ['field' => $id.'.'.$field, 'operation' => $operations[$op], 'value1' => in_array($op, ['true', 'false'], true) ? $op === 'true' : $value];
    }
}
