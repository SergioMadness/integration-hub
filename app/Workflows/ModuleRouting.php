<?php

namespace App\Workflows;

use App\Jobs\RunModuleStep;
use DomainException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\Metrics\Recorder;
use professionalweb\IntegrationHub\Supervisor\Exceptions\StepFailure;
use Throwable;

class ModuleRouting
{
    public function __construct(private readonly WorkflowModule $module) {}

    public function owner(string $operation): string
    {
        if (! config('deployment.enabled')) {
            return config('deployment.application');
        }

        $owners = config('deployment.operations');

        return $owners[$operation] ?? match ($operation) {
            'start', 'condition', 'set-fields', 'workflow-audit', 'transit', 'run-workflow', ConversationContext::READ, ConversationContext::SAVE => config('deployment.hub'),
            default => throw new DomainException("Операция «{$operation}» отключена в конфигурации установки."),
        };
    }

    public function execute(ProcessOptions $config, array $payload, ?string $runId, string $stepId): array
    {
        $owner = $this->owner($config->getSubsystemId());
        $id = $runId === null ? (string) Str::uuid() : hash('sha256', $runId."\0".$stepId);
        if ($runId !== null) {
            Recorder::enqueue($id, $config->getSubsystemId(), $owner, [
                'owner_id' => $config->owner_id, 'flow_id' => Context::getHidden('workflow_flow_id'),
                'run_id' => $runId, 'node_id' => $stepId, 'source' => Context::getHidden('workflow_source', 'manual'),
            ]);
        }
        if ($owner === config('deployment.application')) {
            return $this->module->execute($config, $payload, invocation: $runId ? $id : null);
        }

        $deadline = microtime(true) + config('deployment.step_timeout');
        $job = new RunModuleStep($id, $owner, $config->getSubsystemId(), $config->getOptions(), $config->owner_id, $payload, $deadline, $runId !== null);
        try {
            Bus::dispatch($job->onConnection('rabbitmq')->onQueue('ihub.'.$owner));
        } catch (Throwable $exception) {
            report($exception);
            $job->claim();
            Recorder::deliveryFailed($id, 'delivery');
            throw new DomainException("Не удалось подтвердить доставку задания сервису «{$owner}».");
        }

        do {
            $encrypted = Cache::get($job->replyKey());
            if ($encrypted !== null) {
                $reply = Crypt::decrypt($encrypted);
                if (isset($reply['error'])) {
                    throw isset($reply['failure']) ? new StepFailure($reply['failure']) : new DomainException($reply['error']);
                }

                return $reply['output'];
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);

        $unclaimed = $job->claim();
        Recorder::deliveryFailed($id, $unclaimed ? 'queue_timeout' : 'reply_timeout');
        if ($unclaimed) {
            throw new DomainException("Сервис «{$owner}» не принял задание за отведённое время.");
        }
        throw new DomainException("Сервис «{$owner}» принял задание, но результат не подтверждён за отведённое время.");
    }
}
