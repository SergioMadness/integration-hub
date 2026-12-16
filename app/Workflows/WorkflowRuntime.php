<?php

namespace App\Workflows;

use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\Supervisor\Interfaces\Services\WorkflowRuntime as Runtime;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class WorkflowRuntime implements Runtime
{
    public function __construct(
        private readonly WorkflowRunner $runner,
        private readonly ModuleRouting $routing,
        private readonly ?string $runId = null,
        private readonly bool $preview = false,
        private ?ConversationContext $conversation = null,
    ) {}

    public function execute(array $node, array $payload, array $context): array
    {
        $type = $node['subsystem'];
        $options = $node['_process_options'] ?? [];
        if (in_array($type, [ConversationContext::READ, ConversationContext::SAVE], true)) {
            $this->conversation ??= new ConversationContext;
            $output = $this->conversation->apply($type, $payload);
            if (! $this->preview && $type === ConversationContext::SAVE && ($options['checkpoint'] ?? false) === true) {
                $this->conversation->commit();
            }

            return $output;
        }
        if ($type === 'telegram-send') {
            $options = WorkflowModule::telegramOptions($options, $context);
        }
        $config = new ProcessOptions(['subsystem_id' => $type, 'options' => $options]);
        $config->owner_id = Context::getHidden('workflow_owner');

        return $this->routing->execute($config, $payload, $this->runId, $node['id']);
    }

    public function runChild(string $flowId, array $input): array
    {
        $owner = Context::getHidden('workflow_owner');
        if ($owner === null) {
            throw new DomainException('Для запуска дочернего процесса требуется владелец.');
        }
        try {
            return $this->runner->runSaved(Flow::where('owner_id', $owner)->whereKey(strtolower($flowId)), $input, 'workflow');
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
}
