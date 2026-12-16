<?php

namespace App\Workflows;

use App\Billing\UsageMeter;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class WorkflowRunner
{
    public const MAX_ITERATIONS = 30;

    public function __construct(
        private readonly WorkflowDefinitions $definitions,
        private readonly ModuleRouting $routing,
    ) {}

    /** @param Builder<Flow> $flows */
    public function runSaved(Builder $flows, array $input, string $source, ?WebhookDelivery $delivery = null): array
    {
        $ancestors = Context::getHidden('workflow_ancestors', []);
        // Snapshot the saved definition and reserve the run before calling any external services.
        $reservation = DB::transaction(function () use ($flows, $input, $source, $ancestors, $delivery): array {
            if ($source === 'schedule') {
                // Recheck the pending minute under the publication lock, before charging for the run.
                $flow = $flows->lockForUpdate()->first();
                if (! $flow) {
                    return ['result' => ['status' => 'skipped']];
                }
                DB::table('flow')->where('id', $flow->id)->update(['last_scheduled_at' => now('UTC')->startOfMinute()]);
            } else {
                $flow = ($delivery ? $flows->lockForUpdate() : $flows->sharedLock())->firstOrFail();
            }
            $existing = $delivery?->existing($flow->id);
            if ($existing !== null) {
                return ['result' => $existing];
            }
            abort_unless($flow->is_active, 409, 'Активируйте процесс перед запуском.');
            if (in_array($flow->id, $ancestors, true)) {
                throw new DomainException('Обнаружен цикл вызовов процессов.');
            }
            $graph = $this->definitions->graph($this->definitions->forEditor($flow), $flow->owner_id);
            app(WorkflowIntegrationAccess::class)->authorizeGraph($flow, $graph);
            $conversation = ConversationContext::forRun($flow, $graph, $input);
            $meter = UsageMeter::begin($flow->owner_id, $source, $flow->id);
            DB::table('workflow_runs')->insert([
                'id' => $meter->id, 'flow_id' => $flow->id, 'source' => $source, 'flow_version' => $flow->published_version,
                'delivery_key_hash' => $delivery?->keyHash, 'delivery_body_hash' => $delivery?->bodyHash,
                'status' => 'running', 'steps' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$flow, $graph, $meter, $conversation];
        });
        if (isset($reservation['result'])) {
            return $reservation['result'];
        }
        [$flow, $graph, $meter, $conversation] = $reservation;
        $execute = function () use ($flow, $graph, $meter, $conversation, $input, $ancestors, $delivery): array {
            $result = Context::scope(
                fn (): array => $this->run($graph, $input, false, [], in_array($flow->owner_id, config('workflows.integration_operators'), true), $meter, $conversation),
                hidden: ['workflow_owner' => $flow->owner_id, 'workflow_ancestors' => [...$ancestors, $flow->id]],
            );

            return $this->finishRun($meter, $result, $delivery, $conversation);
        };
        if ($conversation === null) {
            return $execute();
        }
        try {
            return $conversation->withTurn($execute);
        } catch (Throwable $exception) {
            report($exception);
            $error = $exception instanceof DomainException ? $exception->getMessage() : 'Не удалось обработать контекст диалога.';

            return $this->finishRun($meter, ['status' => 'failed', 'steps' => [['id' => $graph->start, 'error' => $error]]], $delivery);
        }
    }

    private function finishRun(UsageMeter $meter, array $result, ?WebhookDelivery $delivery, ?ConversationContext $conversation = null): array
    {
        $route = array_map(fn (array $step): array => Arr::only($step, ['id', 'error', 'child_run_id', 'child_run_ids', 'failed_indices', 'handled'])
            + (isset($step['audit']) ? ['audit' => Crypt::encrypt($step['audit'])] : []), $result['steps']);
        DB::transaction(function () use ($meter, $result, $route, $delivery, $conversation): void {
            if ($result['status'] === 'success') {
                $conversation?->commit();
            }
            $meter->finish($result['status']);
            DB::table('workflow_runs')->where('id', $meter->id)->update([
                'status' => $result['status'], 'steps' => json_encode($route, JSON_THROW_ON_ERROR), 'updated_at' => now(),
                'failed_node_id' => $result['status'] === 'failed' ? Arr::last($route)['id'] : null,
                'delivery_output' => $delivery && $result['status'] === 'success' ? Crypt::encrypt($result['output']) : null,
            ]);
        });

        return ['run_id' => $meter->id] + $result;
    }

    public function run(WorkflowGraph $graph, array $input, bool $preview, array $samples, bool $canCallIntegrations, ?UsageMeter $meter = null, ?ConversationContext $conversation = null, ?Closure $onStep = null): array
    {
        $context = ['original' => $input];
        $trace = [];
        $id = $graph->start;
        $output = $input;
        $runId = $preview ? null : $meter?->id;

        while ($id !== null) {
            $node = $graph->nodes[$id];
            $step = ['id' => $id];
            if ($runId !== null) {
                DB::table('workflow_node_visits')->insert(['run_id' => $runId, 'node_id' => $id, 'started_at' => now()]);
            }
            $executing = false;
            try {
                $payload = $this->mapInput($node['_mapping'] ?? [], $context, $output);
                $step['input'] = $payload;
                $onStep?->__invoke(['type' => 'started', 'step' => $step]);
                $meter?->step();
                $type = $node['subsystem'];
                $options = $node['_process_options'] ?? [];
                if ($type === 'telegram-send') {
                    $options = WorkflowModule::telegramOptions($options, $context);
                }
                $config = new ProcessOptions(['subsystem_id' => $type, 'options' => $options]);
                $config->owner_id = Context::getHidden('workflow_owner');
                if (in_array($type, ['start', 'condition'], true)) {
                    $output = $payload;
                } elseif ($type === 'workflow-audit') {
                    $step['audit'] = $payload['record'] ?? [];
                    $output = $payload;
                } elseif (in_array($type, [ConversationContext::READ, ConversationContext::SAVE], true)) {
                    $conversation ??= new ConversationContext;
                    $output = $conversation->apply($type, $payload);
                    if (! $preview && $type === ConversationContext::SAVE && ($options['checkpoint'] ?? false) === true) {
                        $conversation->commit();
                    }
                } elseif (in_array($type, ['set-fields', 'default-values', 'mapper', 'execute-code'], true)) {
                    $executing = true;
                    $output = $this->routing->execute($config, $payload, $runId, $id);
                } elseif ($preview && $type === 'run-workflow' && ($options['for_each'] ?? false) && ($payload['items'] ?? null) === []) {
                    $output = ['results' => []];
                } elseif ($preview) {
                    if ($type === 'run-workflow' && ($options['for_each'] ?? false)) {
                        $executing = true;
                        $this->iterationItems($payload);
                    }
                    if (! is_array($samples[$id] ?? null)) {
                        throw new DomainException("Задайте тестовый ответ для блока «{$id}».");
                    }
                    $executing = true;
                    $output = $samples[$id];
                    if (isset($output['_simulate_error']) && $output['_simulate_error'] === true) {
                        throw new StepFailure(['status_code' => (int) ($output['status_code'] ?? 0), 'body' => $output['body'] ?? '', 'error_message' => (string) ($output['error_message'] ?? 'Ошибка тестового ответа.')]);
                    }
                    $step['simulated'] = true;
                } elseif ($type === 'run-workflow') {
                    $executing = true;
                    $output = $this->childOutput($options, $payload, $step);
                } else {
                    if (! $canCallIntegrations && ! WorkflowIntegrationAccess::allowsLiveDispatch($type, $config->getOptions())) {
                        throw new DomainException('Для выполнения этого блока требуется допуск оператора установки.');
                    }
                    $executing = true;
                    $output = $this->routing->execute($config, $payload, $runId, $id);
                }
                $executing = false;
                $context[$id] = $output;
                $step += ['output' => $output, 'next' => $graph->next($id, $context)];
            } catch (Throwable $exception) {
                if (! $exception instanceof DomainException) {
                    report($exception);
                }
                $failure = StepFailure::from($exception);
                $step['error'] = $failure->getMessage();
                if ($executing && ($target = WorkflowGraph::errorTarget($node)) !== null) {
                    $output = $context[$id] = $failure->output;
                    $step += ['next' => $target, 'output' => $output, 'handled' => true];
                }
            } finally {
                if ($runId !== null) {
                    DB::table('workflow_node_visits')->where('run_id', $runId)->where('node_id', $id)
                        ->update(['finished_at' => now()]);
                }
            }

            $trace[] = $step;
            $onStep?->__invoke(['type' => 'finished', 'step' => $step]);
            if (isset($step['error']) && empty($step['handled'])) {
                return ['status' => 'failed', 'steps' => $trace];
            }
            $id = $step['next'];
        }

        return ['status' => 'success', 'steps' => $trace, 'output' => $output];
    }

    /** @param array{flow_id: string, for_each?: bool, result_path?: string, on_item_error?: string} $options */
    public function childOutput(array $options, array $payload, array &$step = []): array
    {
        if (! ($options['for_each'] ?? false)) {
            $child = $this->runChild($options['flow_id'], $payload);
            $step['child_run_id'] = $child['run_id'];

            return $this->completedChildOutput($child);
        }

        $items = $this->iterationItems($payload);
        unset($payload['items']);
        $path = $options['result_path'] ?? '';
        $onError = $options['on_item_error'] ?? 'stop';
        $step['child_run_ids'] = [];
        $results = [];
        foreach ($items as $index => $item) {
            // Only handle errors of a started child. Access and quota checks must still stop the block.
            $child = $this->runChild($options['flow_id'], ['item' => $item, 'index' => $index] + $payload);
            $step['child_run_ids'][] = $child['run_id'];
            try {
                $output = $this->completedChildOutput($child);
                if ($path !== '' && ! Arr::has($output, $path)) {
                    throw new DomainException("В результате подпроцесса нет поля «{$path}».");
                }
                $results[] = $path === '' ? $output : Arr::get($output, $path);
            } catch (DomainException $exception) {
                $step['failed_indices'][] = $index;
                if ($onError === 'stop') {
                    throw new DomainException('Элемент '.($index + 1).'. '.$exception->getMessage(), previous: $exception);
                }
                if ($onError === 'continue') {
                    $results[] = null;
                }
            }
        }

        return ['results' => $results];
    }

    private function iterationItems(array $payload): array
    {
        $items = $payload['items'] ?? null;
        if (! is_array($items) || ! array_is_list($items) || count($items) > self::MAX_ITERATIONS) {
            throw new DomainException('Передайте в поле items список не более чем из '.self::MAX_ITERATIONS.' элементов.');
        }

        return $items;
    }

    private function completedChildOutput(array $child): array
    {
        if ($child['status'] === 'failed') {
            $failed = Arr::last($child['steps']);
            throw new DomainException("Дочерний процесс остановился на шаге «{$failed['id']}». ".$failed['error']);
        }

        return $child['output'];
    }

    private function runChild(string $flowId, array $payload): array
    {
        $owner = Context::getHidden('workflow_owner');
        if ($owner === null) {
            throw new DomainException('Для запуска дочернего процесса требуется владелец.');
        }
        try {
            return $this->runSaved(Flow::where('owner_id', $owner)->whereKey(strtolower($flowId)), $payload, 'workflow');
        } catch (ModelNotFoundException) {
            throw new DomainException('Дочерний процесс недоступен.');
        } catch (ValidationException $exception) {
            if ($inputError = Arr::first($exception->errors()['input'] ?? [])) {
                throw new DomainException('Проверьте входные данные дочернего процесса. '.$inputError);
            }
            throw new DomainException('Проверьте схему дочернего процесса. '.Arr::first($exception->errors()['flow_data'] ?? []));
        } catch (HttpExceptionInterface $exception) {
            throw match ($exception->getStatusCode()) {
                402 => new DomainException($exception->getMessage()),
                409 => new DomainException('Активируйте дочерний процесс перед запуском.'),
                default => $exception,
            };
        }
    }

    private function mapInput(array $mapping, array $context, array $previous): array
    {
        if ($mapping === []) {
            return $previous;
        }

        $result = [];
        foreach ($mapping as $source => $targets) {
            if (! Arr::has($context, $source)) {
                continue;
            }
            $value = Arr::get($context, $source);
            foreach ((array) $targets as $target) {
                if ($target === '') {
                    if (is_array($value)) {
                        $result = array_merge($result, $value);
                    }
                } else {
                    Arr::set($result, $target, $value);
                }
            }
        }

        return $result;
    }
}
