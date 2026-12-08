<?php

namespace App\Workflows;

use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\ProcessResponse;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request;
use professionalweb\IntegrationHub\Supervisor\Interfaces\Services\Supervisor;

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
            $step = $this->supervisor->nextProcess($request);
            if ($step !== null) {
                $this->deliveries->reserve($request, $step->getId());
            }

            return $step;
        });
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

            return $this->supervisor->processResponse($response);
        });
    }
}
