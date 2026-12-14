<?php

use App\Models\User;
use App\Workflows\WorkflowDefinitions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;

uses(RefreshDatabase::class);

test('the editor catalog identifies the owning module for each operation', function () {
    $catalog = $this->actingAs(User::factory()->create())->getJson(route('api.subsystems.index'))
        ->assertOk()->collect()->keyBy('id');

    expect($catalog->every(fn (array $operation): bool => filled($operation['module']['id']) && filled($operation['module']['name'])))->toBeTrue()
        ->and($catalog['start']['module'])->toBe($catalog['condition']['module'])
        ->and($catalog['bitrix-get-lead']['module'])->toBe(['id' => 'bitrix24', 'name' => 'Битрикс24'])
        ->and($catalog['telegram-send']['module'])->toBe(['id' => 'messenger', 'name' => 'Мессенджеры'])
        ->and($catalog['get-value-map']['module'])->toBe($catalog['pair-exists']['module'])
        ->and($catalog['value-mapper']['module'])->toBe($catalog['get-value-map']['module'])
        ->and($catalog['mapper']['module'])->not->toBe($catalog['value-mapper']['module']);
});

function editorWorkflow(): array
{
    return [
        'normal' => ['id' => 'normal', 'subsystem' => 'default-values', '_process_options' => ['map' => ['queue' => 'normal']]],
        'priority' => ['id' => 'priority', 'subsystem' => 'default-values', '_process_options' => ['map' => ['queue' => 'priority']]],
        'split' => ['id' => 'split', 'subsystem' => 'condition', 'next' => ['normal', 'priority'], 'condition' => [
            ['field' => 'original.order.total', 'operation' => '>=', 'value1' => '100', 'result' => ['priority']],
        ]],
        'start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['split'], '_ui' => ['x' => 50, 'y' => 90]],
    ];
}

test('an owner can create reopen update and execute both branches of a workflow', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $this->get(route('flows.create'))->assertOk()->assertSee('Проверить схему');
    $this->getJson(route('api.subsystems.index'))->assertOk()->assertJsonFragment(['id' => 'default-values']);
    $nodes = editorWorkflow();
    $this->post(route('flows.store'), ['name' => 'Заказы', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    expect(Str::isUuid($flow->id))->toBeTrue()
        ->and(ProcessOptions::where('flow_id', $flow->id)->count())->toBe(4)
        ->and($flow->data['start']['_ui'])->toBe(['x' => 50, 'y' => 90])
        ->and(Str::isUuid($flow->data['priority']['subsystem']))->toBeTrue();
    $this->get(route('flows.edit', $flow->id))->assertOk()->assertViewHas('initial', fn ($data) => $data['priority']['_process_options']['map']['queue'] === 'priority');

    foreach ([99 => 'normal', 100 => 'priority'] as $total => $branch) {
        $this->postJson(route('flows.run', $flow->id), ['input' => ['order' => ['total' => $total]]])
            ->assertOk()->assertJsonPath('status', 'success')->assertJsonCount(3, 'steps')
            ->assertJsonPath('steps.1.next', $branch)->assertJsonPath('output.queue', $branch);
    }

    $configId = $flow->data['normal']['subsystem'];
    unset($nodes['priority']);
    $nodes['split']['next'] = ['normal'];
    $nodes['split']['condition'] = [];
    $nodes['normal']['_mapping'] = ['original.order.total' => 'price'];
    $this->put(route('flows.update', $flow->id), ['publication_action' => 'publish', 'name' => 'Заказы', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    expect($flow->fresh()->data['normal']['subsystem'])->toBe($configId)
        ->and(ProcessOptions::where('flow_id', $flow->id)->count())->toBe(3);
    $this->postJson(route('flows.run', $flow->id), ['input' => ['order' => ['total' => 0]]])
        ->assertJsonPath('output', ['price' => 0, 'queue' => 'normal']);
    $this->deleteJson(route('api.process-options.destroy', $configId))->assertNotFound();
    $this->actingAs(User::factory()->create());
    $this->get(route('flows.edit', $flow->id))->assertNotFound();
    $this->postJson(route('flows.run', $flow->id), ['input' => []])->assertNotFound();
});

test('rejects invalid graphs before saving any configuration', function (string $problem) {
    $this->actingAs(User::factory()->create());
    $nodes = editorWorkflow();
    match ($problem) {
        'cycle' => $nodes['normal']['next'] = ['split'],
        'dangling' => $nodes['normal']['next'] = ['missing'],
        'roots' => $nodes['start']['next'] = [],
        'fallbacks' => $nodes['split']['condition'] = [],
        'target' => $nodes['split']['condition'][0]['result'] = ['start'],
        'operation' => $nodes['split']['condition'][0]['operation'] = 'unknown',
        'module' => $nodes['split']['subsystem'] = 'unregistered',
        'map' => $nodes['normal']['_mapping'] = ['original' => 'invalid=>target'],
    };
    $this->postJson(route('flows.store'), ['name' => 'Invalid', 'flow_data' => json_encode($nodes)])->assertUnprocessable()->assertJsonValidationErrors('flow_data');
    expect(Flow::count())->toBe(0)->and(ProcessOptions::count())->toBe(0);
})->with(['cycle', 'dangling', 'roots', 'fallbacks', 'target', 'operation', 'module', 'map']);

test('legacy inline nodes can be opened and upgraded to owner-scoped options', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    $nodes = editorWorkflow();
    $flow = new Flow(['owner_id' => $user->uuid, 'name' => 'Old', 'data' => $nodes]);
    $flow->incrementing = false;
    $flow->save();
    $initial = app(WorkflowDefinitions::class)->forEditor($flow);
    expect($initial['normal']['_process_options'])->toBe($nodes['normal']['_process_options']);
    $this->put(route('flows.update', $flow->id), ['publication_action' => 'publish', 'name' => 'Old', 'flow_data' => json_encode($initial)])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', $flow->id), ['input' => []])->assertStatus(409);
    $this->delete(route('flows.destroy', $flow->id))->assertRedirect();
    expect(ProcessOptions::count())->toBe(0);
});

test('preview uses sample output while an authorised live HTTP block sends the mapped payload', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    Http::fake(['https://example.test/orders' => Http::response(['accepted' => true])]);
    $nodes = ['send' => ['id' => 'send', 'subsystem' => 'send-data', '_process_options' => ['url' => 'https://example.test/orders', 'method' => 'POST']]];
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => [], 'samples' => ['send' => ['response' => 'sample']]])
        ->assertOk()->assertJsonPath('steps.0.simulated', true)->assertJsonPath('output.response', 'sample');
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => []])->assertJsonPath('status', 'failed');
    $this->post(route('flows.store'), ['name' => 'HTTP', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $url = route('flows.run', Flow::sole()->id);
    $this->postJson($url, ['input' => []])->assertForbidden();
    Http::assertNothingSent();
    config(['workflows.integration_operators' => [$user->uuid]]);
    $this->postJson($url, ['input' => ['id' => 7]])->assertJsonPath('output.response.accepted', true);
    Http::assertSent(fn ($request) => $request['id'] === 7);
});

test('a streamed preview follows the selected branch and reports the mapped input and output of each step', function (int $total, string $branch) {
    $owner = User::factory()->create();
    $nodes = editorWorkflow();
    $nodes[$branch]['_mapping'] = ['original.order.total' => 'amount'];
    $input = ['order' => ['total' => $total]];
    $response = $this->actingAs($owner)->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => $input, 'stream' => true])
        ->assertOk()->assertStreamed()->assertHeader('Content-Type', 'application/x-ndjson');
    $events = collect(explode("\n", trim($response->streamedContent())))->map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR));

    expect($events->pluck('type')->all())->toBe(['started', 'finished', 'started', 'finished', 'started', 'finished', 'complete'])
        ->and($events->take(6)->pluck('step.id')->all())->toBe(['start', 'start', 'split', 'split', $branch, $branch])
        ->and($events[3]['step']['next'])->toBe($branch)
        ->and($events[4]['step'])->toBe(['id' => $branch, 'input' => ['amount' => $total]])
        ->and($events[5]['step']['output'])->toBe(['amount' => $total, 'queue' => $branch])
        ->and($events->last()['status'])->toBe('success');
    $this->assertDatabaseCount('billing_usage', 1);
    $this->assertDatabaseHas('billing_usage', ['owner_id' => $owner->uuid, 'source' => 'preview', 'status' => 'success', 'steps' => 3]);
    $this->assertDatabaseCount('workflow_node_visits', 0);
})->with([[99, 'normal'], [100, 'priority']]);

test('streamed integration previews return only the current sample or block error', function () {
    Http::fake();
    $nodes = ['send' => ['id' => 'send', 'subsystem' => 'send-data', '_process_options' => ['url' => 'https://example.test/orders', 'method' => 'POST']]];
    $body = ['nodes' => $nodes, 'input' => ['id' => 7], 'stream' => true];
    $this->actingAs(User::factory()->create());
    foreach ([['send' => ['reply' => "Строка\n2"]], []] as $samples) {
        $response = $this->postJson(route('flows.preview'), $body + ['samples' => $samples])->assertOk()->assertStreamed();
        $events = array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), explode("\n", trim($response->streamedContent())));
        expect($events[0])->toBe(['type' => 'started', 'step' => ['id' => 'send', 'input' => ['id' => 7]]])
            ->and($events[1]['type'])->toBe('finished')
            ->and($events[2])->toBe(['type' => 'complete', 'status' => $samples ? 'success' : 'failed']);
        if ($samples) {
            expect($events[1]['step']['simulated'])->toBeTrue()->and($events[1]['step']['output'])->toBe($samples['send']);
        } else {
            expect($events[1]['step']['error'])->toContain('send')->and($events[1]['step'])->not->toHaveKey('output');
        }
    }
    Http::assertNothingSent();
    $this->postJson(route('flows.preview'), ['nodes' => [], 'input' => [], 'stream' => true])
        ->assertUnprocessable()->assertJsonValidationErrors('nodes');
    $this->assertDatabaseCount('billing_usage', 2);
});

test('a Telegram block sends the complete order to its configured chat and checks the bot response', function (array $reply, string $status) {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    config(['workflows.integration_operators' => [$owner->uuid], 'telegram.bot-token' => 'test-token']);
    Http::preventStrayRequests();
    Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response($reply)]);

    $nodes = [
        'ready' => ['id' => 'ready', 'subsystem' => 'start', 'next' => ['telegram']],
        'telegram' => [
            'id' => 'telegram', 'subsystem' => 'telegram-send', 'next' => ['result'],
            '_mapping' => ['ready' => 'params.text'],
            '_process_options' => ['method' => 'sendMessage', 'chat_id' => '12345'],
        ],
        'result' => ['id' => 'result', 'subsystem' => 'default-values', '_mapping' => ['ready' => '']],
    ];
    $order = ['номер' => 'A-42', 'сумма' => 0, 'поручение' => ['куда' => 'Пункт выдачи']];
    $this->post(route('flows.store'), ['name' => 'Telegram', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $result = $this->postJson(route('flows.run', Flow::sole()->id), ['input' => $order])->assertOk()->assertJsonPath('status', $status);
    if ($status === 'success') {
        $result->assertJsonPath('output', $order);
    } else {
        $result->assertJsonPath('steps.1.id', 'telegram')->assertJsonCount(2, 'steps');
    }
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request['chat_id'] === '12345' && json_decode($request['text'], true) === $order);
})->with([
    'accepted' => [['ok' => true, 'result' => ['message_id' => 1]], 'success'],
    'rejected' => [['ok' => false, 'error_code' => 403], 'failed'],
    'missing confirmation' => [[], 'failed'],
]);

test('the saved Telegram HTML template escapes mapped order fields and keeps its line breaks', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    config(['workflows.integration_operators' => [$owner->uuid], 'telegram.bot-token' => 'test-token']);
    Http::preventStrayRequests();
    Http::fake(['https://api.telegram.org/bottest-token/sendMessage' => Http::response(['ok' => true])]);

    $nodes = [
        'ready' => ['id' => 'ready', 'subsystem' => 'start', 'next' => ['notify']],
        'notify' => [
            'id' => 'notify', 'subsystem' => 'telegram-send', '_mapping' => ['ready' => 'params.text'],
            '_process_options' => [
                'method' => 'sendMessage', 'chat_id' => '12345',
                'message_template' => "<b>{{ номер }}</b>\n{{@ready.поручение.куда}} · {{@original.сумма}} · {{примечание}}",
            ],
        ],
    ];
    $this->post(route('flows.store'), ['name' => 'Telegram', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $this->get(route('flows.edit', $flow->id))->assertOk()->assertViewHas('initial', fn ($data) => $data['notify']['_process_options'] === $nodes['notify']['_process_options']);
    $this->postJson(route('flows.run', $flow->id), ['input' => ['номер' => '<42>', 'поручение' => ['куда' => 'А & Б'], 'сумма' => 0]])
        ->assertOk()->assertJsonPath('status', 'success');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request): bool => $request['chat_id'] === '12345' && $request['parse_mode'] === 'HTML'
        && $request['text'] === "<b>&lt;42&gt;</b>\nА &amp; Б · 0 · —");
});

test('a webhook runs just its active workflow and rotating or revoking its key invalidates the previous token', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $this->post(route('flows.store'), ['name' => 'Webhook', 'is_active' => 1, 'flow_data' => json_encode(editorWorkflow())]);
    $flow = Flow::sole();
    $tokenUrl = route('flows.webhook-token', $flow->id);
    $hook = route('flows.webhook', $flow->id);
    $history = route('flows.runs', $flow->id);
    $this->postJson($hook, [])->assertUnauthorized();
    $token = $this->postJson($tokenUrl)->assertOk()->json('token');
    expect($token)->not->toBe($flow->fresh()->webhook_token_hash);
    $this->actingAs(User::factory()->create());
    $this->postJson($tokenUrl)->assertNotFound();
    $this->getJson($history)->assertNotFound();
    $this->withToken($token)->postJson($hook, ['order' => ['total' => 100]])->assertOk()->assertJsonPath('output.queue', 'priority');
    $this->actingAs($owner);
    $this->getJson($history)->assertOk()->assertJsonCount(1)->assertJsonPath('0.source', 'webhook')->assertJsonPath('0.steps.2.id', 'priority');
    $this->put(route('flows.update', $flow->id), ['publication_action' => 'publish', 'name' => 'Off', 'is_active' => 0, 'flow_data' => json_encode(editorWorkflow())]);
    $this->withToken($token)->postJson($hook, ['order' => []])->assertStatus(409);
    $replacement = $this->postJson($tokenUrl)->json('token');
    $this->withToken($token)->postJson($hook, ['order' => []])->assertNotFound();
    $this->deleteJson($tokenUrl)->assertOk();
    $this->withToken($replacement)->postJson($hook, ['order' => []])->assertNotFound();
});

test('branch predicates keep zero and false distinct from missing data', function (string $op, mixed $expected, array $input, string $branch) {
    $nodes = editorWorkflow();
    $nodes['split']['condition'][0] = ['field' => 'original.value', 'operation' => $op, 'value1' => $expected, 'result' => ['priority']];
    $this->actingAs(User::factory()->create())->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => $input])
        ->assertJsonPath('output.queue', $branch);
})->with([
    ['empty', null, [], 'priority'],
    ['empty', null, ['value' => 0], 'normal'],
    ['!|empty', null, ['value' => false], 'priority'],
    ['=', 'false', ['value' => false], 'priority'],
    ['!=', 'ab', ['value' => 'cd'], 'priority'],
    ['in', ['a', 'b'], ['value' => 'b'], 'priority'],
    ['<', '3', ['value' => '2'], 'priority'],
    ['>', '3', ['value' => 'text'], 'normal'],
]);

test('registered value map operations share the configured namespace during a live run', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $nodes = [
        'store' => ['id' => 'store', 'subsystem' => 'value-mapper', 'next' => ['lookup'], '_process_options' => ['namespace' => 'test']],
        'lookup' => ['id' => 'lookup', 'subsystem' => 'get-value-map', '_process_options' => ['namespace' => 'test']],
    ];
    $this->post(route('flows.store'), ['name' => 'Lookup', 'is_active' => 1, 'flow_data' => json_encode($nodes)]);
    $this->postJson(route('flows.run', Flow::sole()->id), ['input' => ['key' => 'alpha', 'value' => 'beta']])
        ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('output.value', 'beta');
    $other = User::factory()->create();
    $this->actingAs($other);
    $this->post(route('flows.store'), ['name' => 'Lookup', 'is_active' => 1, 'flow_data' => json_encode(['lookup' => $nodes['lookup']])]);
    $otherFlow = Flow::where('owner_id', $other->uuid)->sole();
    $this->postJson(route('flows.run', $otherFlow->id), ['input' => ['key' => 'alpha']])
        ->assertJsonPath('status', 'success')->assertJsonPath('output', []);
});

test('the order template previews an executable example and preserves input strings exactly', function () {
    $this->actingAs(User::factory()->create());
    $nodes = $this->get(route('flows.create', ['template' => 'orders']))->assertOk()->viewData('initial');
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => ['order' => ['total' => 150], 'tag' => ' A ', 'note' => '']])
        ->assertOk()->assertJsonPath('output.queue', 'priority')->assertJsonPath('output.tag', ' A ')->assertJsonPath('output.note', '');
});
