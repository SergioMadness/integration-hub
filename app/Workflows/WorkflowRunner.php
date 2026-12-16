<?php

namespace App\Workflows;

use App\Billing\UsageMeter;
use Closure;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Metrics\Recorder;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;
use professionalweb\IntegrationHub\Supervisor\Services\SubprocessRunner;
use professionalweb\IntegrationHub\Supervisor\Services\WorkflowRunner as Engine;
use Throwable;

class WorkflowRunner
{
    public function __construct(
        private readonly WorkflowDefinitions $definitions,
        private readonly ModuleRouting $routing,
        private readonly Engine $engine,
        private readonly SubprocessRunner $subprocesses,
    ) {}

    /** @param Builder<Flow> $flows */
    public function runSaved(Builder $flows, array $input, string $source, ?WebhookDelivery $delivery = null): array
    {
        $ancestors = Context::getHidden('workflow_ancestors', []);
        // Snapshot the saved definition and reserve the run before calling any external services.
        try {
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
                    return ['result' => $existing, 'flow' => $flow];
                }
                abort_unless($flow->is_active, 409, 'Активируйте процесс перед запуском.');
                $ancestors = SubprocessRunner::enter($flow->id, $ancestors);
                $graph = $this->definitions->graph($this->definitions->forEditor($flow), $flow->owner_id);
                app(WorkflowIntegrationAccess::class)->authorizeGraph($flow, $graph);
                $conversation = ConversationContext::forRun($flow, $graph, $input);
                $meter = UsageMeter::begin($flow->owner_id, $source, $flow->id);
                DB::table('workflow_runs')->insert([
                    'id' => $meter->id, 'flow_id' => $flow->id, 'source' => $source, 'flow_version' => $flow->published_version,
                    'delivery_key_hash' => $delivery?->keyHash, 'delivery_body_hash' => $delivery?->bodyHash,
                    'status' => 'running', 'steps' => '[]', 'created_at' => now(), 'updated_at' => now(),
                ]);

                return [$flow, $graph, $meter, $conversation, $ancestors];
            });
        } catch (Throwable $error) {
            if ($source === 'mcp') {
                Recorder::call('mcp', 'rejected', ['error_code' => 'rejected']);
            }
            throw $error;
        }
        $started = hrtime(true);
        if (in_array($source, ['webhook', 'operator', 'mcp'], true)) {
            $flow = $reservation['flow'] ?? $reservation[0];
            $deliveryMetrics = ['owner_id' => $flow->owner_id, 'flow_id' => $flow->id,
                'run_id' => $reservation['result']['run_id'] ?? $reservation[2]->id];
            $outcome = isset($reservation['result']) ? 'duplicate' : 'accepted';
            if ($source === 'mcp') {
                Recorder::call('mcp', $outcome, $deliveryMetrics);
            } else {
                request()->attributes->set('metrics.delivery', ['outcome' => $outcome] + $deliveryMetrics);
            }
        }
        if (isset($reservation['result'])) {
            return $reservation['result'];
        }
        [$flow, $graph, $meter, $conversation, $ancestors] = $reservation;
        $execute = function () use ($flow, $graph, $meter, $conversation, $input, $ancestors, $delivery, $started, $source): array {
            $result = Context::scope(
                fn (): array => $this->run($graph, $input, false, [], in_array($flow->owner_id, config('workflows.integration_operators'), true), $meter, $conversation),
                hidden: ['workflow_owner' => $flow->owner_id, 'workflow_ancestors' => $ancestors, 'workflow_flow_id' => $flow->id, 'workflow_source' => $source],
            );

            return $this->finishRun($meter, $result, $delivery, $started, $conversation);
        };
        if ($conversation === null) {
            return $execute();
        }
        try {
            return $conversation->withTurn($execute);
        } catch (Throwable $exception) {
            report($exception);
            $error = $exception instanceof DomainException ? $exception->getMessage() : 'Не удалось обработать контекст диалога.';

            return $this->finishRun($meter, ['status' => 'failed', 'steps' => [['id' => $graph->start, 'error' => $error]]], $delivery, $started);
        }
    }

    private function finishRun(UsageMeter $meter, array $result, ?WebhookDelivery $delivery, int $started, ?ConversationContext $conversation = null): array
    {
        $route = array_map(fn (array $step): array => Arr::only($step, ['id', 'error', 'child_run_id', 'child_run_ids', 'failed_indices', 'handled'])
            + (isset($step['audit']) ? ['audit' => Crypt::encrypt($step['audit'])] : []), $result['steps']);
        DB::transaction(function () use ($meter, $result, $route, $delivery, $conversation, $started): void {
            if ($result['status'] === 'success') {
                $conversation?->commit();
            }
            $meter->finish($result['status']);
            DB::table('workflow_runs')->where('id', $meter->id)->update([
                'status' => $result['status'], 'steps' => json_encode($route, JSON_THROW_ON_ERROR), 'updated_at' => now(),
                'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
                'failed_node_id' => $result['status'] === 'failed' ? Arr::last($route)['id'] : null,
                'delivery_output' => $delivery && $result['status'] === 'success' ? Crypt::encrypt($result['output']) : null,
            ]);
        });

        return ['run_id' => $meter->id] + $result;
    }

    public function run(WorkflowGraph $graph, array $input, bool $preview, array $samples, bool $canCallIntegrations, ?UsageMeter $meter = null, ?ConversationContext $conversation = null, ?Closure $onStep = null): array
    {
        $runId = $preview ? null : $meter?->id;
        $runtime = new WorkflowRuntime($this, $this->routing, $runId, $preview, $conversation);
        $observe = function (array $event) use ($graph, $meter, $runId, $preview, $canCallIntegrations, $onStep): void {
            $id = $event['step']['id'];
            if ($event['type'] === 'started') {
                if ($runId !== null) {
                    DB::table('workflow_node_visits')->insert(['run_id' => $runId, 'node_id' => $id, 'started_at' => now()]);
                }
                $onStep?->__invoke($event);
                $meter?->step();
                $node = $graph->nodes[$id];
                if (! $preview && ! $canCallIntegrations && ! WorkflowIntegrationAccess::allowsLiveDispatch($node['subsystem'], $node['_process_options'] ?? [])) {
                    throw new DomainException('Для выполнения этого блока требуется допуск оператора установки.');
                }

                return;
            }
            if ($runId !== null) {
                DB::table('workflow_node_visits')->where('run_id', $runId)->where('node_id', $id)->update(['finished_at' => now()]);
            }
            $onStep?->__invoke($event);
        };

        return $this->engine->run($graph, $input, $runtime, $preview, $samples, $observe);
    }

    public function childOutput(array $options, array $payload): array
    {
        return $this->subprocesses->run(new WorkflowRuntime($this, $this->routing), $options, $payload);
    }
}
