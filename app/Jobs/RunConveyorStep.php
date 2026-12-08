<?php

namespace App\Jobs;

use App\Workflows\ConveyorDeliveries;
use App\Workflows\ModuleRouting;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubCommon\Jobs\EventToProcess;
use Throwable;

class RunConveyorStep implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        private readonly string $service,
        private readonly EventData $event,
        private readonly ProcessOptions $options,
    ) {}

    public function handle(ConveyorDeliveries $deliveries, ModuleRouting $routing): void
    {
        if (! $deliveries->claim($this->event)) {
            return;
        }
        try {
            if (! config('deployment.enabled') || config('deployment.application') !== $this->service
                || $routing->owner($this->options->getSubsystemId()) !== $this->service) {
                throw new DomainException('Исполнитель шага изменился во время доставки задания.');
            }
        } catch (DomainException $exception) {
            $deliveries->fail(ConveyorDeliveries::id($this->event), $this->event->getId(), $exception->getMessage());

            return;
        }
        (new EventToProcess($this->event, $this->options))->handle();
    }

    public function failed(?Throwable $exception): void
    {
        app(ConveyorDeliveries::class)->fail(ConveyorDeliveries::id($this->event), $this->event->getId());
    }
}
