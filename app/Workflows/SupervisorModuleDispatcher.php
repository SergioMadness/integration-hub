<?php

namespace App\Workflows;

use App\Jobs\RunConveyorStep;
use DomainException;
use Illuminate\Support\Facades\Bus;
use professionalweb\IntegrationHub\IntegrationHubCommon\Events\EventToSupervisor;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubCommon\Models\ProcessResponse;
use professionalweb\IntegrationHub\Supervisor\Interfaces\Services\Dispatcher as DispatcherContract;
use professionalweb\IntegrationHub\Supervisor\Services\Dispatcher;

class SupervisorModuleDispatcher extends Dispatcher
{
    public function __construct(private readonly ModuleRouting $routing, private readonly ConveyorDeliveries $deliveries) {}

    public function dispatch(EventData $event, ProcessOptions $processOptions): DispatcherContract
    {
        try {
            $owner = $this->routing->owner($processOptions->getSubsystemId());
        } catch (DomainException $exception) {
            event(new EventToSupervisor(new ProcessResponse($event, $processOptions->getId(), false, $exception->getMessage())));

            return $this;
        }

        if ($owner === config('deployment.application')) {
            if ($this->deliveries->claim($event)) {
                if (in_array($processOptions->getSubsystemId(), ['start', 'condition'], true)) {
                    event(new EventToSupervisor(new ProcessResponse($event, $processOptions->getId())));
                } else {
                    $this->sendEvent($event, $processOptions);
                }
            }
        } else {
            Bus::dispatch((new RunConveyorStep($owner, $event, $processOptions))->onConnection('rabbitmq')->onQueue('ihub.'.$owner));
        }

        return $this;
    }
}
