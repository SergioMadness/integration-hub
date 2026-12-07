<?php

namespace App\Workflows;

use App\Billing\UsageMeter;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use professionalweb\IntegrationHub\Code\CodeOptions;
use professionalweb\IntegrationHub\Code\Sandbox;
use professionalweb\IntegrationHub\DefaultValues\Interfaces\DefaultValuesSubsystem;
use professionalweb\IntegrationHub\IntegrationHubCommon\Events\EventToProcess;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventRequest;
use professionalweb\IntegrationHub\Mapper\Interfaces\MapperSubsystem;
use professionalweb\IntegrationHub\SendData\Services\ConnectedRequest;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class WorkflowRunner
{
    public function __construct(private readonly WorkflowDefinitions $definitions) {}

    /** @param Builder<Flow> $flows */
    public function runSaved(Builder $flows, array $input, string $source, ?WebhookDelivery $delivery = null): array
    {
        $ancestors = Context::getHidden('workflow_ancestors', []);
        // Snapshot the saved definition and reserve the run before calling any external services.
        $reservation = DB::transaction(function () use ($flows, $source, $ancestors, $delivery): array {
            $flow = ($delivery ? $flows->lockForUpdate() : $flows->sharedLock())->firstOrFail();
            $existing = $delivery?->existing($flow->id);
            if ($existing !== null) {
                return ['existing' => $existing];
            }
            abort_unless($flow->is_active, 409, 'Активируйте процесс перед запуском.');
            if (in_array($flow->id, $ancestors, true)) {
                throw new DomainException('Обнаружен цикл вызовов процессов.');
            }
            $graph = $this->definitions->graph($this->definitions->forEditor($flow), $flow->owner_id);
            app(WorkflowIntegrationAccess::class)->authorizeGraph($flow, $graph);
            $meter = UsageMeter::begin($flow->owner_id, $source, $flow->id);
            DB::table('workflow_runs')->insert([
                'id' => $meter->id, 'flow_id' => $flow->id, 'source' => $source, 'flow_version' => $flow->published_version,
                'delivery_key_hash' => $delivery?->keyHash, 'delivery_body_hash' => $delivery?->bodyHash,
                'status' => 'running', 'steps' => '[]', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$flow, $graph, $meter];
        });
        if (isset($reservation['existing'])) {
            return $reservation['existing'];
        }
        [$flow, $graph, $meter] = $reservation;

        $result = Context::scope(
            fn (): array => $this->run($graph, $input, false, [], in_array($flow->owner_id, config('workflows.integration_operators'), true), $meter),
            hidden: ['workflow_owner' => $flow->owner_id, 'workflow_ancestors' => [...$ancestors, $flow->id]],
        );
        $route = array_map(fn (array $step): array => Arr::only($step, ['id', 'error', 'child_run_id']), $result['steps']);
        DB::transaction(function () use ($meter, $result, $route, $delivery): void {
            $meter->finish($result['status']);
            DB::table('workflow_runs')->where('id', $meter->id)->update([
                'status' => $result['status'], 'steps' => json_encode($route, JSON_THROW_ON_ERROR), 'updated_at' => now(),
                'delivery_output' => $delivery && $result['status'] === 'success' ? Crypt::encrypt($result['output']) : null,
            ]);
        });

        return ['run_id' => $meter->id] + $result;
    }

    public function run(WorkflowGraph $graph, array $input, bool $preview, array $samples, bool $canCallIntegrations, ?UsageMeter $meter = null): array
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
            try {
                $payload = $this->mapInput($node['_mapping'] ?? [], $context, $output);
                $step['input'] = $payload;
                $meter?->step();
                $type = $node['subsystem'];
                $config = new ProcessOptions(['subsystem_id' => $type, 'options' => $node['_process_options'] ?? []]);
                $config->owner_id = Context::getHidden('workflow_owner');
                if (in_array($type, ['start', 'condition'], true)) {
                    $output = $payload;
                } elseif (in_array($type, [DefaultValuesSubsystem::SUBSYSTEM_ID, MapperSubsystem::SUBSYSTEM_ID], true)) {
                    $handler = app($type === DefaultValuesSubsystem::SUBSYSTEM_ID ? DefaultValuesSubsystem::class : MapperSubsystem::class);
                    $output = $handler->setProcessOptions($config)->process(new EventRequest(['body' => $payload]))->getData();
                } elseif ($type === CodeOptions::ID) {
                    $output = app(Sandbox::class)->run($config->getOptions(), $payload);
                } elseif ($preview) {
                    if (! is_array($samples[$id] ?? null)) {
                        throw new DomainException("Задайте тестовый ответ для блока «{$id}».");
                    }
                    $output = $samples[$id];
                    $step['simulated'] = true;
                } elseif ($type === 'run-workflow') {
                    $child = $this->runChild($config->getOptions()['flow_id'], $payload);
                    $step['child_run_id'] = $child['run_id'];
                    if ($child['status'] === 'failed') {
                        $failed = Arr::last($child['steps']);
                        throw new DomainException("Дочерний процесс остановился на шаге «{$failed['id']}». ".$failed['error']);
                    }
                    $output = $child['output'];
                } else {
                    if (! $canCallIntegrations && ! WorkflowIntegrationAccess::allowsLiveDispatch($type, $config->getOptions())) {
                        throw new DomainException('Для выполнения этого блока требуется допуск оператора установки.');
                    }
                    $output = $this->dispatch($config, $payload);
                }
            } catch (Throwable $exception) {
                if (! $exception instanceof DomainException) {
                    report($exception);
                }
                $trace[] = $step + ['error' => $exception instanceof DomainException ? $exception->getMessage() : 'Модуль вернул ошибку. Проверьте настройки и входные данные.'];

                return ['status' => 'failed', 'steps' => $trace];
            } finally {
                if ($runId !== null) {
                    DB::table('workflow_node_visits')->where('run_id', $runId)->where('node_id', $id)
                        ->update(['finished_at' => now()]);
                }
            }

            $context[$id] = $output;
            $next = $graph->next($id, $context);
            $trace[] = $step + ['output' => $output, 'next' => $next];
            $id = $next;
        }

        return ['status' => 'success', 'steps' => $trace, 'output' => $output];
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

    private function dispatch(ProcessOptions $config, array $payload): array
    {
        if ($config->isRemote()) {
            throw new DomainException('Этот блок требует удалённого обработчика очереди.');
        }

        if ($config->subsystem_id === 'send-data') {
            $options = $config->options;
            if (filled($options['connection_id'] ?? null)) {
                return app(ConnectedRequest::class)->send($options, $config->owner_id, $payload);
            }
            $url = $options['url'] ?? '';
            $method = strtoupper($options['method'] ?? '');
            if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
                || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
                || ! in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                throw new DomainException('Укажите HTTP(S) URL и метод запроса.');
            }
            $client = Http::withoutRedirecting()->timeout(15)->connectTimeout(5);
            if ($method !== 'GET' && ! ($options['json'] ?? false)) {
                $client->asForm();
            }
            $client->withHeaders($options['headers'] ?? []);
            $response = $client->{strtolower($method)}($url, $payload);
            if (! $response->successful()) {
                throw new DomainException("HTTP-запрос завершился с кодом {$response->status()}.");
            }

            return ['response' => $response->json() ?? $response->body()];
        }

        $telegram = $config->subsystem_id === 'telegram-send';
        if ($telegram) {
            $options = $config->getOptions();
            if (blank($options['bot-token'] ?? null)) {
                unset($options['bot-token']);
                $config->options = $options;
            }
            if (blank($options['bot-token'] ?? config('telegram.bot-token'))) {
                throw new DomainException('Укажите токен бота Telegram в настройках блока или TELEGRAM_BOT_TOKEN в .env.');
            }
            if (filled($options['chat_id'] ?? null)) {
                $payload['params']['chat_id'] = $options['chat_id'];
            }
            if (($payload['method'] ?? $options['method'] ?? '') === 'sendMessage') {
                $payload['params'] = $this->telegramMessageParams($payload['params'] ?? [], $options['message_template'] ?? '');
            }
        }

        $event = new EventToProcess(new EventRequest(['body' => $payload]), $config);
        try {
            $result = collect(event($event))->last(fn ($response): bool => $response instanceof EventData);
        } catch (ConnectionException $exception) {
            if (! $telegram) {
                throw $exception;
            }
            throw new DomainException('Не удалось подключиться к Telegram.');
        }
        if ($result === null) {
            throw new DomainException('Для модуля не зарегистрирован обработчик.');
        }
        $output = $result->getData();
        if ($telegram && ($output['telegram_response']['ok'] ?? false) !== true) {
            $code = $output['telegram_response']['error_code'] ?? null;
            throw new DomainException($code ? "Telegram отклонил запрос (код {$code})." : 'Telegram не подтвердил выполнение запроса.');
        }

        return $output;
    }

    private function telegramMessageParams(array $params, string $template): array
    {
        $text = $params['text'] ?? null;
        if (blank($template)) {
            if (is_array($text)) {
                $params['text'] = json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            }

            return $params;
        }

        $fields = is_array($text) ? $text : ['text' => $text];
        $params['text'] = preg_replace_callback('/\{\{\s*([\pL\pN_-]+(?:\.[\pL\pN_-]+)*)\s*\}\}/u', static function (array $match) use ($fields): string {
            $value = Arr::get($fields, $match[1]) ?? '—';

            return e(is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }, $template);
        $params['parse_mode'] = 'HTML';
        unset($params['entities']);

        return $params;
    }
}
