<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Supervisor\Services\PublishedWorkflowRunner;

uses(RefreshDatabase::class);

test('a separate conveyor can execute the published graph using only package services', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $publish = function (string $name, array $nodes): Flow {
        $this->post(route('flows.store'), ['name' => $name, 'is_active' => 1, 'flow_data' => json_encode($nodes)])
            ->assertSessionHasNoErrors();

        return Flow::where('name', $name)->sole();
    };
    $child = $publish('File', [
        'input' => ['id' => 'input', 'subsystem' => 'start', 'next' => ['send']],
        'send' => ['id' => 'send', 'subsystem' => 'send-data', '_mapping' => ['input.item' => 'url', 'input.ticket' => 'issue']],
    ]);
    $parent = $publish('Attachments', [
        'start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['files']],
        'files' => ['id' => 'files', 'subsystem' => 'run-workflow', '_process_options' => [
            'flow_id' => $child->id, 'for_each' => true, 'result_path' => 'response.id',
        ]],
    ]);

    $runner = app(PublishedWorkflowRunner::class);
    $dispatch = function (ProcessOptions $options, array $payload): array {
        expect($options->getSubsystemId())->toBe('send-data');

        return ['response' => ['id' => $payload['issue'].'/'.$payload['url']]];
    };
    $input = ['items' => ['a', 'b'], 'ticket' => 'J-1'];
    $run = $runner->run($owner->uuid, $parent->id, $input, $dispatch);
    expect($run['status'])->toBe('success')
        ->and($run['output'])->toBe(['results' => ['J-1/a', 'J-1/b']])
        ->and($run['steps'][1]['child_run_ids'])->toHaveCount(2);
    $this->assertDatabaseCount('workflow_runs', 0);
    $this->assertDatabaseCount('billing_usage', 0);

    $foreign = User::factory()->create();
    expect(fn () => $runner->run($foreign->uuid, $parent->id, $input, $dispatch))->toThrow(DomainException::class);
    $child->update(['is_active' => false]);
    expect($runner->run($owner->uuid, $parent->id, $input, $dispatch)['status'])->toBe('failed');
});
