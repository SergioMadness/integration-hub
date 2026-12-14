<?php

namespace App\Workflows;

use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class WorkflowGraph
{
    public readonly string $start;

    public readonly array $nodes;

    public function __construct(array $nodes)
    {
        if (! $nodes || count($nodes) > 200) {
            self::invalid('Схема должна содержать от 1 до 200 блоков.');
        }

        $parents = array_fill_keys(array_keys($nodes), []);
        foreach ($nodes as $id => &$node) {
            if (! is_string($id) || ! preg_match('/^[a-zA-Z0-9_-]{1,120}$/D', $id)
                || in_array($id, ['original', '__proto__', 'prototype', 'constructor'], true)
                || ! is_array($node) || ($node['id'] ?? null) !== $id || ! is_string($node['subsystem'] ?? null)) {
                self::invalid('Проверьте идентификатор и модуль каждого блока.');
            }
            $node['next'] ??= [];
            $node['condition'] ??= [];
            if (! is_array($node['next']) || ! array_is_list($node['next'])
                || ! is_array($node['condition']) || ! array_is_list($node['condition'])) {
                self::invalid("Некорректные переходы блока «{$id}».");
            }
            foreach ($node['next'] as $to) {
                if (! is_string($to) || ! isset($parents[$to]) || in_array($id, $parents[$to], true)) {
                    self::invalid("Блок «{$id}» содержит повторный или неизвестный переход.");
                }
                $parents[$to][] = $id;
            }
            $targets = [];
            $hasErrorEdge = false;
            foreach ($node['condition'] as $rule) {
                $target = $rule['result'][0] ?? null;
                $op = $rule['operation'] ?? null;
                if (! is_array($rule) || ! is_string($target) || $rule['result'] !== [$target]
                    || ! in_array($target, $node['next'], true) || isset($targets[$target])
                    || ($op !== 'on-error' && ! self::fieldPath($rule['field'] ?? null))
                    || ! in_array($op, ['=', '!=', '>', '<', '>=', '<=', 'in', 'empty', '!|empty', 'on-error'], true)) {
                    self::invalid("Проверьте условие перехода из блока «{$id}».");
                }
                if ($op === 'on-error') {
                    if ($hasErrorEdge) {
                        self::invalid("У блока «{$id}» уже есть переход при ошибке.");
                    }
                    $hasErrorEdge = true;
                }
                $value = $rule['value1'] ?? null;
                if (! in_array($op, ['empty', '!|empty', 'on-error'], true)
                    && ! is_scalar($value) && ! ($op === 'in' && is_array($value) && array_is_list($value)
                        && array_all($value, fn ($item): bool => is_scalar($item)))) {
                    self::invalid("Укажите значение условия в блоке «{$id}».");
                }
                $targets[$target] = true;
            }
            if (count($node['next']) - count($targets) > 1) {
                self::invalid("У блока «{$id}» может быть только один выход без условия.");
            }
        }
        unset($node);

        $roots = array_keys(array_filter($parents, fn (array $incoming): bool => $incoming === []));
        if (count($roots) !== 1) {
            self::invalid('Соедините блоки в одну схему с единственным началом.');
        }
        $this->start = $roots[0];
        $ready = $roots;
        $ordered = [];
        $degrees = array_map(count(...), $parents);
        while ($ready !== []) {
            $id = array_shift($ready);
            $nodes[$id]['prev'] = $parents[$id];
            $ordered[$id] = $nodes[$id];
            foreach ($nodes[$id]['next'] as $next) {
                if (--$degrees[$next] === 0) {
                    $ready[] = $next;
                }
            }
        }
        if (count($ordered) !== count($nodes)) {
            self::invalid('В схеме есть цикл. Удалите обратную связь.');
        }
        $this->nodes = $ordered;
    }

    public static function fieldPath(mixed $path): bool
    {
        return is_string($path) && strlen($path) <= 255 && preg_match('/^[\pL\pN_-]+(?:\.[\pL\pN_-]+)*$/uD', $path) === 1;
    }

    public static function invalid(string $message): never
    {
        throw ValidationException::withMessages(['flow_data' => $message]);
    }

    public function next(string $id, array $context): ?string
    {
        return self::successor($this->nodes[$id], $context);
    }

    public static function successor(array $node, array $context): ?string
    {
        $fallback = array_fill_keys($node['next'], true);
        foreach ($node['condition'] as $rule) {
            $target = $rule['result'][0];
            unset($fallback[$target]);
            if ($rule['operation'] === 'on-error') {
                continue;
            }
            if (self::matches($rule, Arr::get($context, $rule['field']))) {
                return $target;
            }
        }

        return array_key_first($fallback);
    }

    public static function errorTarget(array $node): ?string
    {
        foreach ($node['condition'] ?? [] as $rule) {
            if ($rule['operation'] === 'on-error') {
                return $rule['result'][0];
            }
        }

        return null;
    }

    private static function matches(array $rule, mixed $actual): bool
    {
        $op = $rule['operation'];
        $empty = in_array($actual, [null, '', []], true) || ($actual instanceof \stdClass && (array) $actual === []);
        if ($op === 'empty' || $op === '!|empty') {
            return $op === 'empty' ? $empty : ! $empty;
        }
        if (! is_scalar($actual)) {
            return false;
        }

        $value = $rule['value1'];
        $asText = static fn (mixed $v): string => is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        if ($op === 'in') {
            $values = is_array($value) ? $value : array_map(trim(...), explode(',', $asText($value)));

            return in_array($asText($actual), array_map($asText, $values), true);
        }
        if ($op === '=' || $op === '!=') {
            return ($asText($actual) === $asText($value)) === ($op === '=');
        }
        if (! is_numeric($actual) || ! is_numeric($value)) {
            return false;
        }

        return match ($op) {
            '>' => $actual > $value,
            '<' => $actual < $value,
            '>=' => $actual >= $value,
            '<=' => $actual <= $value,
        };
    }
}
