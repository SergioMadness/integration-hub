<?php

namespace App\Workflows\Imports;

use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;

final class DifyImport
{
    public function convert(array $document, string $fallback): ImportedWorkflow
    {
        $graph = $document['workflow']['graph'] ?? null;
        $nodes = ImportedWorkflow::nodeList($graph['nodes'] ?? null);
        $edges = $graph['edges'] ?? null;
        if (! is_array($edges) || ! array_is_list($edges)) {
            ImportedWorkflow::fail('В экспорте Dify отсутствует список workflow.graph.edges.');
        }
        $flow = new ImportedWorkflow(ImportedWorkflow::title($document['app']['name'] ?? null, $fallback));
        $blocks = [];
        foreach ($nodes as $node) {
            $data = $node['data'] ?? null;
            if (($node['type'] ?? null) === 'custom-note') {
                continue;
            }
            if (! empty($node['parentId']) || ! empty($node['parentNode']) || ! empty($data['isInIteration']) || ! empty($data['isInLoop'])
                || in_array($data['type'] ?? null, ['iteration', 'loop'], true)) {
                ImportedWorkflow::fail('Вложенные циклы и итерации Dify требуют ручного переноса.');
            }
            $id = $flow->add($node['id'] ?? null, $data['title'] ?? null, $data['type'] ?? null, $node['position']['x'] ?? null, $node['position']['y'] ?? null);
            $blocks[$id] = $data;
        }

        $outgoing = [];
        foreach ($edges as $edge) {
            $from = $flow->id($edge['source'] ?? null);
            $to = $flow->id($edge['target'] ?? null);
            $handle = $edge['sourceHandle'] ?? 'source';
            if (! is_string($handle) || isset($outgoing[$from][$handle])) {
                ImportedWorkflow::fail('У каждого выхода Dify должно быть одно назначение. Параллельные ветки требуют ручного переноса.');
            }
            $outgoing[$from][$handle] = $to;
        }
        foreach ($blocks as $id => $data) {
            $exits = $outgoing[$id] ?? [];
            if ($data['type'] === 'if-else') {
                $this->branches($flow, $id, $data, $exits, $blocks);

                continue;
            }
            foreach ($exits as $handle => $to) {
                if (! in_array($handle, ['source', 'fail-branch'], true)) {
                    ImportedWorkflow::fail("Выход «{$handle}» блока «{$flow->nodes[$id]['_ui']['label']}» требует ручного переноса.");
                }
                $flow->connect($id, $to, $handle === 'fail-branch' ? ['operation' => 'on-error'] : null);
            }
            $this->operation($flow, $id, $data, $blocks);
        }

        return $flow;
    }

    private function path(ImportedWorkflow $flow, mixed $selector, array $blocks): ?string
    {
        if (! is_array($selector) || ! array_is_list($selector) || count($selector) < 2
            || ! array_all($selector, fn ($key) => is_string($key) || is_int($key))) {
            return null;
        }
        $source = array_shift($selector);
        if (in_array($source, ['env', 'conversation', 'rag'], true)) {
            return null;
        }
        if ($source === 'sys') {
            return $selector === ['query'] ? 'original.query' : null;
        }
        $id = $flow->id($source);
        $type = $blocks[$id]['type'];
        if ($type === 'llm' && $selector[0] === 'text') {
            $selector[0] = 'ai_response';
        } elseif ($type === 'code') {
            array_unshift($selector, 'result');
        } elseif ($type === 'http-request' && $selector[0] === 'body') {
            $selector[0] = 'response';
        }
        $path = $id.'.'.implode('.', $selector);

        return WorkflowGraph::fieldPath($path) ? $path : null;
    }

    private function branches(ImportedWorkflow $flow, string $id, array $data, array $exits, array $blocks): void
    {
        $operations = ['is' => '=', 'is not' => '!=', '=' => '=', '≠' => '!=', '>' => '>', '<' => '<', '≥' => '>=', '≤' => '<=', 'empty' => 'empty', 'not empty' => '!|empty'];
        $cases = $data['cases'] ?? null;
        $label = $flow->nodes[$id]['_ui']['label'];
        if (! is_array($cases) || ! array_is_list($cases) || $cases === []) {
            ImportedWorkflow::fail("У блока «{$label}» отсутствуют условия Dify.");
        }
        $flow->operation($id, 'condition');
        foreach ($cases as $case) {
            $port = $case['case_id'] ?? null;
            $condition = $case['conditions'][0] ?? [];
            $field = $this->path($flow, $condition['variable_selector'] ?? null, $blocks);
            $op = $condition['comparison_operator'] ?? null;
            $value = $condition['value'] ?? null;
            if (! is_string($port) || ! isset($exits[$port]) || ! is_array($case['conditions'] ?? null) || count($case['conditions']) !== 1
                || $field === null || ! is_string($op) || ! isset($operations[$op])
                || (! in_array($op, ['empty', 'not empty'], true) && (! is_scalar($value) || (is_string($value) && str_contains($value, '{{'))))) {
                ImportedWorkflow::fail("В блоке «{$label}» каждая ветка должна иметь выход и одно простое сравнение поля с постоянным значением.");
            }
            $flow->connect($id, $exits[$port], ['field' => $field, 'operation' => $operations[$op], 'value1' => $value]);
            unset($exits[$port]);
        }
        if (isset($exits['false'])) {
            $flow->connect($id, $exits['false']);
            unset($exits['false']);
        }
        if ($exits !== []) {
            ImportedWorkflow::fail("В файле есть неизвестный выход условия «{$label}».");
        }
    }

    private function mapping(ImportedWorkflow $flow, mixed $fields, array $blocks): ?array
    {
        if (! is_array($fields) || ! array_is_list($fields)) {
            return null;
        }
        $mapping = [];
        foreach ($fields as $field) {
            $source = $this->path($flow, $field['value_selector'] ?? null, $blocks);
            $name = $field['variable'] ?? null;
            if ($source === null || ! WorkflowGraph::fieldPath($name)) {
                return null;
            }
            $mapping[$source][] = $name;
        }

        return $mapping;
    }

    private function operation(ImportedWorkflow $flow, string $id, array $data, array $blocks): void
    {
        switch ($data['type']) {
            case 'start':
                $flow->operation($id, 'start');
                $inputs = [];
                foreach (is_array($data['variables'] ?? null) ? $data['variables'] : [] as $variable) {
                    $key = $variable['variable'] ?? null;
                    if (WorkflowGraph::fieldPath($key)) {
                        $inputs[$key] = $variable['default'] ?? match ($variable['type'] ?? '') {
                            'number' => 0, 'checkbox' => false, 'file-list' => [], default => '',
                        };
                    }
                }
                if ($inputs !== []) {
                    $flow->nodes[$id]['_ui']['inputTemplate'] = json_encode($inputs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
                break;
            case 'end':
                $mapping = $this->mapping($flow, $data['outputs'] ?? [], $blocks);
                if ($mapping !== null) {
                    $flow->operation($id, 'set-fields', ['keep_input' => $mapping !== []]);
                    $flow->nodes[$id]['_mapping'] = $mapping;
                }
                break;
            case 'http-request':
                $flow->http($id, $data);
                break;
            case 'code':
                $language = $data['code_language'] ?? null;
                $code = $data['code'] ?? null;
                $mapping = $this->mapping($flow, $data['variables'] ?? [], $blocks);
                if (in_array($language, ['python3', 'javascript'], true) && is_string($code) && trim($code) !== '' && strlen($code) < 32700 && $mapping !== null) {
                    $python = $language === 'python3';
                    $args = $mapping ? 'input' : '{}';
                    $flow->operation($id, 'execute-code', [
                        'language' => $python ? 'python' : 'javascript', 'code' => $code.($python ? "\nreturn main(**{$args})" : "\nreturn main({$args});"),
                    ], 'Проверьте код функции main и сопоставление входных полей перед первым запуском.');
                    $flow->nodes[$id]['_mapping'] = $mapping;
                }
                break;
            case 'llm':
                $this->llm($flow, $id, $data, $blocks);
                break;
            case 'answer':
                $answer = $data['answer'] ?? null;
                if (is_string($answer) && ! str_contains($answer, '{{')) {
                    $flow->operation($id, 'set-fields', ['values' => ['answer' => $answer]]);
                } elseif (is_string($answer) && preg_match('/^\{\{#([^{}#]+)#\}\}$/D', $answer, $match)) {
                    $path = $this->path($flow, explode('.', $match[1]), $blocks);
                    if ($path !== null) {
                        $flow->operation($id, 'set-fields', ['keep_input' => true]);
                        $flow->nodes[$id]['_mapping'] = [$path => 'answer'];
                    }
                }
                break;
        }
    }

    private function llm(ImportedWorkflow $flow, string $id, array $data, array $blocks): void
    {
        $model = $data['model'] ?? [];
        $messages = $data['prompt_template'] ?? null;
        if (! in_array($model['provider'] ?? null, ['openai', 'langgenius/openai/openai'], true)
            || ! is_string($model['name'] ?? null) || ! is_array($messages) || ! array_is_list($messages)) {
            return;
        }
        $options = ['model' => $model['name'], 'render_templates' => true];
        $mapping = [];
        foreach ($messages as $message) {
            $key = match ($message['role'] ?? '') {
                'user' => 'prompt', 'system' => 'system_prompt', default => null,
            };
            if ($key === null || isset($options[$key]) || ! is_string($message['text'] ?? null)) {
                return;
            }
            $complete = true;
            $options[$key] = preg_replace_callback('/\{\{#([^{}#]+)#\}\}/', function ($match) use ($flow, $blocks, &$mapping, &$complete) {
                $source = $this->path($flow, explode('.', $match[1]), $blocks);
                if ($source === null) {
                    $complete = false;

                    return '';
                }
                $mapping[$source] ??= 'var'.(count($mapping) + 1);

                return '{{'.$mapping[$source].'}}';
            }, $message['text']);
            if (! $complete) {
                return;
            }
        }
        if (isset($options['prompt'])) {
            if (is_numeric($model['completion_params']['temperature'] ?? null)) {
                $options['temperature'] = $model['completion_params']['temperature'];
            }
            $flow->operation($id, 'ai-openai', $options, 'Проверьте модель OpenAI, сообщения и настройки контекста. Будут использованы учётные данные этой установки.');
            $flow->nodes[$id]['_mapping'] = $mapping;
        }
    }
}
