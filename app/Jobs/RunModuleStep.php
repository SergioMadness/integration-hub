<?php

namespace App\Jobs;

use App\Workflows\ModuleRouting;
use App\Workflows\WorkflowModule;
use DomainException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\Metrics\Recorder;
use professionalweb\IntegrationHub\Supervisor\Exceptions\StepFailure;
use Throwable;

class RunModuleStep implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(
        public readonly string $invocation,
        private readonly string $service,
        private readonly string $operation,
        private readonly array $options,
        private readonly ?string $ownerId,
        private readonly array $payload,
        private readonly float $deadline,
        private readonly bool $metered = false,
    ) {}

    public function replyKey(): string
    {
        return 'ihub:module:'.$this->invocation.':reply';
    }

    public function claim(): bool
    {
        // Keep the claim through the deadline so broker redelivery cannot repeat an external call.
        return Cache::add('ihub:module:'.$this->invocation.':claim', true, $this->retention());
    }

    public function handle(ModuleRouting $routing, WorkflowModule $module): void
    {
        if (microtime(true) >= $this->deadline || ! $this->claim()) {
            return;
        }

        try {
            if (! config('deployment.enabled') || $this->service !== config('deployment.application') || $routing->owner($this->operation) !== $this->service) {
                throw new DomainException("Операция «{$this->operation}» больше не назначена сервису «{$this->service}».");
            }
            $config = new ProcessOptions(['subsystem_id' => $this->operation, 'options' => $this->options]);
            $config->owner_id = $this->ownerId;
            $output = Context::scope(
                fn (): array => $module->execute($config, $this->payload, invocation: ($this->metered ?? false) ? $this->invocation : null),
                hidden: ['workflow_owner' => $this->ownerId],
            );
            $reply = ['output' => $output];
        } catch (Throwable $exception) {
            if (! $exception instanceof DomainException) {
                report($exception);
            }
            if ($this->metered ?? false) {
                Recorder::deliveryFailed($this->invocation, 'worker');
            }
            $failure = StepFailure::from($exception);
            $reply = ['error' => $failure->getMessage(), 'failure' => $failure->output];
        }

        Cache::put($this->replyKey(), Crypt::encrypt($reply), $this->retention());
    }

    private function retention(): int
    {
        return max(60, (int) ceil($this->deadline - microtime(true)) + 60);
    }
}
