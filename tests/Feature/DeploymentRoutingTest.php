<?php

use App\Jobs\RunModuleStep;
use App\Models\User;
use App\Workflows\ConveyorDeliveries;
use App\Workflows\DeploymentSupervisor;
use App\Workflows\ModuleRouting;
use App\Workflows\SupervisorModuleDispatcher;
use App\Workflows\WorkflowModule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubCommon\Events\EventToSupervisor;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubCommon\Models\ProcessResponse;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventRequest;
use professionalweb\IntegrationHub\Supervisor\Interfaces\Services\Supervisor;

uses(RefreshDatabase::class);

function deploymentRequest(string $type): EventRequest
{
    $event = new EventRequest(['body' => [], 'request_type' => $type]);
    $event->incrementing = false;
    $event->save();

    return $event;
}

test('a published flow keeps its result and history when its module moves to a queue worker', function () {
    $this->actingAs(User::factory()->create());
    $nodes = ['step' => ['id' => 'step', 'subsystem' => 'default-values', '_process_options' => ['map' => ['routed' => 'yes']]]];
    $this->post(route('flows.store'), ['name' => 'Deployment', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $before = $flow->data;
    $url = route('flows.run', $flow->id);
    $input = ['input' => ['id' => 17]];
    $expected = ['id' => 17, 'routed' => 'yes'];
    $this->postJson($url, $input)->assertJsonPath('output', $expected);

    config([
        'deployment.enabled' => true, 'deployment.application' => 'hub',
        'deployment.operations' => ['default-values' => 'transforms'],
        'queue.connections.rabbitmq' => ['driver' => 'sync'],
    ]);
    $connections = [];
    Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$connections) {
        $connections[] = $event->connectionName;
        config(['deployment.application' => 'transforms']);
    });
    Event::listen(JobProcessed::class, fn () => config(['deployment.application' => 'hub']));
    $response = $this->postJson($url, $input)->assertOk()->assertJsonPath('output', $expected);
    $this->assertDatabaseHas('workflow_node_visits', ['run_id' => $response->json('run_id'), 'node_id' => 'step']);
    expect($connections)->toBe(['rabbitmq'])->and($flow->fresh()->data)->toBe($before);
});

test('external preview and permissions are checked before remote dispatch', function () {
    $this->actingAs(User::factory()->create());
    $nodes = ['send' => ['id' => 'send', 'subsystem' => 'send-data', '_process_options' => ['url' => 'https://example.test', 'method' => 'POST']]];
    $this->post(route('flows.store'), ['name' => 'Webhook', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    config(['deployment.enabled' => true, 'deployment.operations' => ['send-data' => 'outbound']]);
    Queue::fake();
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'samples' => ['send' => ['mock' => true]], 'input' => []])
        ->assertOk()->assertJsonPath('steps.0.simulated', true);
    $this->postJson(route('flows.run', Flow::sole()->id), ['input' => []])->assertForbidden();
    Queue::assertNothingPushed();
});

test('redelivered module jobs perform the external action once and preserve the reply', function () {
    $options = ['url' => 'https://example.test', 'method' => 'POST'];
    config(['deployment.enabled' => true, 'deployment.application' => 'sender', 'deployment.operations' => ['send-data' => 'sender']]);
    Http::fake(['https://example.test' => Http::response(['accepted' => true])]);
    $job = new RunModuleStep((string) Str::uuid(), 'sender', 'send-data', $options, null, [], microtime(true) + 5);
    app()->call([$job, 'handle']);
    app()->call([$job, 'handle']);
    Http::assertSentCount(1);
    expect(Crypt::decrypt(Cache::get($job->replyKey())))->toBe(['output' => ['response' => ['accepted' => true]]]);
});

test('a delayed delivery cannot execute after the caller times out', function () {
    config([
        'deployment.enabled' => true, 'deployment.application' => 'hub', 'deployment.operations' => ['send-data' => 'sender'],
        'deployment.step_timeout' => 0,
    ]);
    Queue::fake();
    $config = new ProcessOptions(['subsystem_id' => 'send-data', 'options' => ['url' => 'https://example.test', 'method' => 'POST']]);
    expect(fn () => app(ModuleRouting::class)->execute($config, [], null, 'send'))->toThrow(DomainException::class, 'не принял задание');
    config(['deployment.application' => 'sender']);
    Http::preventStrayRequests();
    Queue::assertPushedOn('ihub.sender', RunModuleStep::class, function (RunModuleStep $job) {
        $job->handle(app(ModuleRouting::class), app(WorkflowModule::class));

        return true;
    });
    Http::assertNothingSent();
});

test('the conveyor uses deployment placement for saved steps with legacy transport options', function () {
    Event::fake([EventToSupervisor::class]);
    config(['deployment.enabled' => true, 'deployment.application' => 'hub', 'deployment.operations' => ['default-values' => 'hub']]);
    $config = new ProcessOptions(['subsystem_id' => 'default-values', 'options' => ['is_remote' => true, 'queue' => 'old', 'map' => ['processed' => 'yes']]]);
    $config->id = (string) Str::uuid();
    $event = deploymentRequest('placement');
    $event->setStatus(EventData::STATUS_QUEUE)->setNextStep((string) Str::uuid(), 'process')->save();
    app(ConveyorDeliveries::class)->reserve($event, $config->id);
    app(SupervisorModuleDispatcher::class)->dispatch($event, $config);
    Event::assertDispatched(EventToSupervisor::class, fn ($event) => $event->getProcessResponse()->getEventData()->getData() === ['processed' => 'yes']);
});

test('a late conveyor result cannot complete another node sharing the same process options', function () {
    $flow = (string) Str::uuid();
    $configId = (string) Str::uuid();
    $event = deploymentRequest('deduplication');
    $event->setStatus(EventData::STATUS_QUEUE)->setCurrentStep($flow, 'start')->setNextStep($flow, 'first')->save();
    $first = clone $event;
    $deliveries = app(ConveyorDeliveries::class);
    $deliveries->reserve($event, $configId);
    expect($deliveries->claim($event))->toBeTrue()->and($deliveries->claim($event))->toBeFalse();
    $delegate = Mockery::mock(Supervisor::class);
    $delegate->shouldReceive('processResponse')->once()->andReturnUsing(function () use ($event) {
        $event->move()->save();

        return $event;
    });
    $guard = new DeploymentSupervisor($delegate, $deliveries);
    $firstResult = new ProcessResponse($first, $configId);
    $guard->processResponse($firstResult);
    $event->setNextStep($flow, 'second')->save();
    $deliveries->reserve($event, $configId);
    $guard->processResponse($firstResult);
    expect($event->fresh()->getNextStep())->toBe('second')->and($deliveries->claim($event))->toBeTrue();
    $duplicateRequest = clone $first;
    $duplicateRequest->setNextStep('', '');
    expect($guard->nextProcess($duplicateRequest))->toBeNull();
});

test('the conveyor follows the published threshold and passes only the chosen predecessor to the join', function (int $amount, string $branch) {
    $this->actingAs(User::factory()->create());
    $nodes = [
        'check' => ['id' => 'check', 'subsystem' => 'condition', 'next' => ['priority', 'standard'],
            'condition' => [['field' => 'original.amount', 'operation' => '>=', 'value1' => 100, 'result' => ['priority']]]],
        'priority' => ['id' => 'priority', 'subsystem' => 'default-values', 'next' => ['join']],
        'standard' => ['id' => 'standard', 'subsystem' => 'default-values', 'next' => ['join']],
        'join' => ['id' => 'join', 'subsystem' => 'default-values'],
    ];
    $this->post(route('flows.store'), ['name' => 'Order', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $event = deploymentRequest('order');
    $event->setStatus(EventData::STATUS_QUEUE)->setCurrentStep($flow->id, 'check')->setData(['original' => ['amount' => $amount]])->save();
    $deliveries = app(ConveyorDeliveries::class);
    $supervisor = new DeploymentSupervisor(Mockery::mock(Supervisor::class), $deliveries);
    $step = $supervisor->nextProcess($event);
    expect($step->getId())->toBe($flow->data[$branch]['subsystem'])
        ->and($event->fresh()->getNextStep())->toBe($branch)
        ->and($deliveries->claim($event))->toBeTrue()
        ->and($deliveries->complete($event, $step->getId()))->toBeTrue();

    $event->move()->save();
    expect($supervisor->nextProcess($event)->getMapping())->toBe([$branch => ''])
        ->and($event->fresh()->getNextStep())->toBe('join');
})->with([[99, 'standard'], [100, 'priority'], [101, 'priority']]);

test('a rejected HTTP request returns an error to the conveyor supervisor', function () {
    Event::fake([EventToSupervisor::class]);
    Http::preventStrayRequests();
    Http::fake(['https://example.test' => Http::response([], 404)]);
    config(['deployment.enabled' => true, 'deployment.application' => 'hub', 'deployment.operations' => ['send-data' => 'hub']]);
    $config = new ProcessOptions(['subsystem_id' => 'send-data', 'options' => ['url' => 'https://example.test', 'method' => 'POST']]);
    $config->id = (string) Str::uuid();
    $event = deploymentRequest('http-error');
    $event->setStatus(EventData::STATUS_QUEUE)->setNextStep((string) Str::uuid(), 'send')->save();
    app(ConveyorDeliveries::class)->reserve($event, $config->id);
    app(SupervisorModuleDispatcher::class)->dispatch($event, $config);
    Event::assertDispatched(EventToSupervisor::class, fn ($message) => ! $message->getProcessResponse()->isSucceed()
        && str_contains($message->getProcessResponse()->getProcessResponse(), '404'));
    Http::assertSentCount(1);
});

test('expired conveyor executions record an outcome and reject a delayed worker', function () {
    $event = deploymentRequest('expires');
    $flow = (string) Str::uuid();
    $event->setStatus(EventData::STATUS_QUEUE)->setCurrentStep($flow, 'start')->setNextStep($flow, 'first')->save();
    $configId = (string) Str::uuid();
    $deliveries = app(ConveyorDeliveries::class);
    $deliveries->reserve($event, $configId);
    expect($deliveries->claim($event))->toBeTrue();
    $this->travel(config('deployment.step_timeout') + 1)->seconds();
    $deliveries->expire();
    $stored = $event->fresh();
    expect($stored->getStatus())->toBe(EventData::STATUS_FAILED)
        ->and($stored->processing_info['process_response'][$configId]['response'])->toContain('не подтвердил результат')
        ->and($deliveries->claim($event))->toBeFalse();
});

test('a failed published conveyor step picks the error edge and carries its HTTP response', function () {
    $this->actingAs(User::factory()->create());
    $nodes = [
        'first' => ['id' => 'first', 'subsystem' => 'start', 'next' => ['call']],
        'call' => ['id' => 'call', 'subsystem' => 'send-data', 'next' => ['ok', 'recover'], 'condition' => [['operation' => 'on-error', 'result' => ['recover']]]],
        'ok' => ['id' => 'ok', 'subsystem' => 'condition'],
        'recover' => ['id' => 'recover', 'subsystem' => 'condition'],
    ];
    $this->post(route('flows.store'), ['name' => 'Recovery', 'is_active' => true, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $event = deploymentRequest('failure');
    $event->setStatus(EventData::STATUS_QUEUE)->setCurrentStep($flow->id, 'first')->save();
    $deliveries = app(ConveyorDeliveries::class);
    $supervisor = new DeploymentSupervisor(Mockery::mock(Supervisor::class), $deliveries);
    $options = $supervisor->nextProcess($event);
    expect($options->id)->toBe($flow->data['call']['subsystem']);
    $event->setData(['status_code' => 422, 'body' => '{"error":"missing field"}', 'error_message' => 'HTTP 422']);
    $nextEvent = $supervisor->processResponse(new ProcessResponse($event, $options->id, false, 'HTTP 422'));
    expect($nextEvent->getData()['call']['status_code'])->toBe(422)
        ->and($supervisor->nextProcess($nextEvent)->id)->toBe($flow->data['recover']['subsystem']);
});
