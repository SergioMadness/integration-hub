<?php

namespace App\Workflows;

use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\ProcessResponse;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions as StoredOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request;
use professionalweb\IntegrationHub\Metrics\Recorder;
use professionalweb\IntegrationHub\Supervisor\Interfaces\Services\Supervisor;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;

class DeploymentSupervisor implements Supervisor
{
    public function __construct(private readonly Supervisor $supervisor, private readonly ConveyorDeliveries $deliveries) {}

    public function nextProcess(EventData $request): ?ProcessOptions
    {
        return DB::transaction(function () use ($request): ?ProcessOptions {
            $stored = Request::lockForUpdate()->findOrFail($request->getId());
            if ($stored->getNextStep() !== '' || $stored->getStatus() !== $request->getStatus()
                || ! in_array($stored->getStatus(), [EventData::STATUS_NEW, EventData::STATUS_QUEUE, EventData::STATUS_RETRY], true)
                || ConveyorDeliveries::id($stored) !== ConveyorDeliveries::id($request)) {
                return null;
            }
            $flow = $request->getCurrentFlow() !== '' ? Flow::find($request->getCurrentFlow()) : null;
            $head = $flow?->head()?->getId();
            $step = isset($flow->data[$head]['_auto_mapping'])
                ? $this->nextPublishedStep($flow, $head, $request)
                : $this->supervisor->nextProcess($request);
            if ($step !== null) {
                $this->deliveries->reserve($request, $step->getId());
                $operation = $step->getSubsystemId();
                if (isset(config('metrics.modules')[$operation])) {
                    Recorder::enqueue(ConveyorDeliveries::id($request), $operation,
                        config('deployment.operations')[$operation] ?? config('deployment.hub'), [
                            'request_id' => $request->getId(), 'source' => 'events', 'node_id' => $request->getNextStep(),
                            'flow_id' => $request->processing_info['next_flow'] ?? $request->getCurrentFlow(),
                            'owner_id' => $step->owner_id ?? $flow?->owner_id, 'attempt' => 1 + $request->getAttemptQty(),
                        ]);
                }
            }

            return $step;
        });
    }

    private function nextPublishedStep(Flow $flow, string $head, EventData $request): ?StoredOptions
    {
        $current = $request->getCurrentStep();
        $body = $request->getData();
        $next = $current === '' ? $head : WorkflowGraph::successor($flow->data[$current], $body);
        if ($current !== '' && ($request->processing_info['handled_error_step'] ?? null) === $current) {
            $next = WorkflowGraph::errorTarget($flow->data[$current]) ?? $next;
        }
        $request->setNextStep($flow->id, $next ?? '');
        if ($next === null) {
            $request->setStatus(EventData::STATUS_SUCCESS)->save();

            return null;
        }

        $node = $flow->data[$next];
        $options = StoredOptions::where('owner_id', $flow->owner_id)->where('flow_id', $flow->id)->find($node['subsystem']);
        if (! $options) {
            $request->setProcessResponse($node['subsystem'], 'Параметры опубликованного шага недоступны.', false)
                ->setStatus(EventData::STATUS_FAILED)->stopPropagation()->save();

            return null;
        }
        if ($node['_auto_mapping'] ?? false) {
            $options->mapping = [($current === '' ? 'original' : $current) => ''];
        }
        if ($options->getSubsystemId() === 'telegram-send') {
            $options->options = WorkflowModule::telegramOptions($options->getOptions(), $body);
        }
        $request->setStatus(EventData::STATUS_QUEUE)->save();

        return $options;
    }

    public function processResponse(ProcessResponse $response): EventData
    {
        $event = $response->getEventData();

        return DB::transaction(function () use ($event, $response): EventData {
            $stored = Request::lockForUpdate()->findOrFail($event->getId());
            if ($stored->getStatus() !== EventData::STATUS_QUEUE || ConveyorDeliveries::id($stored) !== ConveyorDeliveries::id($event)
                || ! $this->deliveries->complete($event, $response->getProcessId())) {
                return $stored;
            }

            if (! $response->isSucceed() && $this->deliveries->continueAfterFailure(
                $stored, $response->getProcessId(), (string) $response->getProcessResponse(), $event->getData(),
            )) {
                return $stored;
            }

            return $this->supervisor->processResponse($response);
        });
    }
}
