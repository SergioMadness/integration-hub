<?php

namespace App\Workflows;

use Illuminate\Support\Facades\Context;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request;
use professionalweb\IntegrationHub\Supervisor\Exceptions\StepFailure;
use professionalweb\IntegrationHub\Supervisor\Models\WorkflowGraph;
use Throwable;

class ConveyorModule
{
    public function __construct(private readonly WorkflowModule $module) {}

    /** Execute the claimed delivery in the original event context so retries keep their request identity. */
    public function process(EventData $event, ProcessOptions $options): ?string
    {
        try {
            $output = Context::scope(function () use ($event, $options): array {
                $type = $options->getSubsystemId();
                $input = $event->getData();
                if (in_array($type, ['start', 'condition', 'workflow-audit'], true)) {
                    return $input;
                }
                if ($type === 'run-workflow') {
                    return app(WorkflowRunner::class)->childOutput($options->getOptions(), $input);
                }
                if (in_array($type, [ConversationContext::READ, ConversationContext::SAVE], true)) {
                    $flow = Flow::where('owner_id', $options->owner_id)->findOrFail($event->getCurrentFlow());
                    $original = Request::findOrFail($event->getId())->getData()['original'];
                    $conversation = ConversationContext::forInput($flow, $original);

                    return $conversation->withTurn(function () use ($conversation, $type, $input): array {
                        $output = $conversation->apply($type, $input);
                        $conversation->commit();

                        return $output;
                    });
                }

                return $this->module->execute($options, $input, $event, ConveyorDeliveries::id($event));
            }, hidden: ['workflow_owner' => $options->owner_id, 'workflow_ancestors' => [$event->getCurrentFlow()]]);
            $event->setData($output);

            return null;
        } catch (Throwable $exception) {
            report($exception);
            $node = Flow::find($event->processing_info['next_flow'] ?? $event->getCurrentFlow())?->data[$event->getNextStep()] ?? [];
            if (isset($node['_auto_mapping']) && WorkflowGraph::errorTarget($node) !== null) {
                $event->setData(StepFailure::from($exception)->output);
            }

            return $exception instanceof \DomainException ? $exception->getMessage() : 'Модуль вернул ошибку. Проверьте настройки и входные данные.';
        }
    }
}
