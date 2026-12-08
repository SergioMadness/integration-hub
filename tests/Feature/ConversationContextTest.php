<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs($this->owner = User::factory()->create());
    $this->nodes = [
        'read' => ['id' => 'read', 'subsystem' => 'read-context', 'next' => ['end', 'save'], 'condition' => [
            ['field' => 'original.patch', 'operation' => '!|empty', 'result' => ['save']],
        ]],
        'save' => ['id' => 'save', 'subsystem' => 'save-context', '_mapping' => ['original.patch' => 'state'], 'next' => ['end']],
        'end' => ['id' => 'end', 'subsystem' => 'read-context'],
    ];
    $this->post(route('flows.store'), ['name' => 'Диалог', 'is_active' => 1, 'flow_data' => json_encode($this->nodes)])
        ->assertSessionHasNoErrors();
    $this->flow = Flow::sole();
    $this->runUrl = route('flows.run', $this->flow);
});

test('the editor exposes both context blocks and successive turns merge selected fields', function () {
    $catalog = $this->getJson(route('api.subsystems.index'))->assertOk()->collect()->keyBy('id');
    expect($catalog['read-context']['name'])->toBe('Прочитать контекст')
        ->and($catalog['save-context']['available_fields'])->toHaveKey('state');
    $chat = ['message' => ['chat' => ['id' => -42]], 'bot_id' => 1];
    $this->postJson($this->runUrl, ['input' => $chat])->assertJsonPath('status', 'success')
        ->assertSee('"state":{}', false);
    $state = ['stage' => 'awaiting_order', 'customer' => ['id' => 72], 'paid' => false];
    $this->postJson($this->runUrl, ['input' => $chat + ['patch' => $state]])->assertJsonPath('output.state', $state);
    $this->postJson($this->runUrl, ['input' => ['chat_id' => '-42', 'bot_id' => '1', 'patch' => ['stage' => 'order_received', 'order' => 0]]])
        ->assertJsonPath('steps.0.output.state.stage', 'awaiting_order')
        ->assertJsonPath('output.state.stage', 'order_received')->assertJsonPath('output.state.customer.id', 72)
        ->assertJsonPath('output.state.paid', false)->assertJsonPath('output.state.order', 0);
    $this->postJson($this->runUrl, ['input' => ['bot_id' => 1, 'callback_query' => ['message' => ['chat' => ['id' => -42]]]]])
        ->assertJsonPath('output.state.stage', 'order_received');
    expect(DB::table('workflow_conversations')->sole()->state)->not->toContain('order_received');
});

test('conversations are isolated across chats bots flows and owners', function () {
    $chat = ['chat_id' => 0, 'bot_id' => 'one'];
    $this->postJson($this->runUrl, ['input' => $chat + ['patch' => ['order' => 'private']]])->assertJsonPath('status', 'success');
    foreach ([['chat_id' => 1, 'bot_id' => 'one'], ['chat_id' => 0, 'bot_id' => 'two'], ['chat_id' => 0]] as $other) {
        $this->postJson($this->runUrl, ['input' => $other])->assertJsonPath('output.state', []);
    }
    $this->post(route('flows.store'), ['name' => 'Другой процесс', 'is_active' => 1, 'flow_data' => json_encode($this->nodes)])
        ->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::where('name', 'Другой процесс')->sole()), ['input' => $chat])->assertJsonPath('output.state', []);
    $this->actingAs($other = User::factory()->create());
    $this->postJson($this->runUrl, ['input' => $chat])->assertNotFound();
    $this->flow->update(['owner_id' => $other->uuid, 'data' => $this->nodes]);
    $this->postJson($this->runUrl, ['input' => $chat])->assertJsonPath('output.state', []);
    $this->assertDatabaseCount('workflow_conversations', 1);
});

test('a preview can exercise read after write without reading or writing the live chat', function () {
    $this->postJson($this->runUrl, ['input' => ['chat_id' => 42, 'patch' => ['stage' => 'live']]])->assertJsonPath('status', 'success');
    $this->postJson(route('flows.preview'), ['nodes' => $this->nodes, 'input' => ['chat_id' => 42, 'patch' => ['stage' => 'preview']]])
        ->assertJsonPath('steps.0.output.state', [])->assertJsonPath('output.state.stage', 'preview');
    $this->postJson($this->runUrl, ['input' => ['chat_id' => 42]])->assertJsonPath('output.state.stage', 'live');
});

test('failed turns discard staged updates and webhook replay retains its original result', function () {
    $nodes = $this->nodes;
    $nodes['end']['next'] = ['send'];
    $nodes['end']['condition'] = [['field' => 'original.fail', 'operation' => '=', 'value1' => true, 'result' => ['send']]];
    $nodes['send'] = ['id' => 'send', 'subsystem' => 'send-data', '_process_options' => ['url' => 'https://chat.test', 'method' => 'POST']];
    $this->put(route('flows.update', $this->flow), ['name' => 'Диалог', 'is_active' => 1, 'publication_action' => 'publish', 'flow_data' => json_encode($nodes)])
        ->assertSessionHasNoErrors();
    config(['workflows.integration_operators' => [$this->owner->uuid]]);
    Http::fake(['*' => Http::response([], 500)]);
    $token = $this->postJson(route('flows.webhook-token', $this->flow))->json('token');
    $hook = route('flows.webhook', $this->flow);
    $body = ['chat_id' => 42, 'patch' => ['stage' => 'first']];
    $this->withToken($token);
    $original = $this->postJson($hook, $body, ['Idempotency-Key' => 'bot.update-1'])->assertOk()->json();
    $this->postJson($hook, ['chat_id' => 42, 'patch' => ['stage' => 'second']], ['Idempotency-Key' => 'bot.update-2'])->assertOk();
    $this->postJson($hook, $body + ['fail' => true], ['Idempotency-Key' => 'bot.update-3'])->assertUnprocessable();
    $this->postJson($hook, $body, ['Idempotency-Key' => 'bot.update-1'])->assertExactJson($original);
    $this->postJson($hook, ['chat_id' => 42])->assertJsonPath('output.state.stage', 'second');
    $this->assertDatabaseCount('workflow_runs', 4);
    Http::assertSentCount(1);
});

test('invalid chat identifiers and invalid state cannot overwrite another conversation', function () {
    foreach ([[], ['chat_id' => true], ['chat_id' => ' '], ['chat_id' => 1, 'bot_id' => []]] as $input) {
        $this->postJson($this->runUrl, ['input' => $input])->assertUnprocessable()->assertJsonValidationErrors('input');
    }
    $this->assertDatabaseCount('workflow_runs', 0);
    $this->postJson($this->runUrl, ['input' => ['chat_id' => 1, 'patch' => 'invalid']])
        ->assertJsonPath('status', 'failed')->assertJsonPath('steps.1.id', 'save');
    $this->assertDatabaseCount('workflow_conversations', 0);
});

test('a child workflow uses its mapped chat identity and returns a useful error if it is missing', function () {
    $nodes = ['child' => ['id' => 'child', 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $this->flow->id],
        '_mapping' => ['original.contact' => 'chat_id', 'original.fields' => 'patch']]];
    $this->post(route('flows.store'), ['name' => 'Родитель', 'is_active' => 1, 'flow_data' => json_encode($nodes)])
        ->assertSessionHasNoErrors();
    $url = route('flows.run', Flow::where('name', 'Родитель')->sole());
    $this->postJson($url, ['input' => ['contact' => 'chat', 'fields' => ['stage' => 'child']]])
        ->assertJsonPath('output.state.stage', 'child');
    $this->postJson($this->runUrl, ['input' => ['chat_id' => 'chat']])->assertJsonPath('output.state.stage', 'child');
    $this->postJson($url, ['input' => []])->assertJsonPath('status', 'failed')
        ->assertJsonPath('steps.0.error', fn ($error) => str_contains($error, 'chat_id'));
});
