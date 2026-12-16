<?php

use App\Models\User;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mcp\Client\Client;
use Mcp\Client\Transport\HttpTransport;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use Psr\Http\Message\RequestInterface;

uses(RefreshDatabase::class);

function hubToken(User $owner, bool $edit = true, bool $run = true): string
{
    $response = test()->actingAs($owner)->post(route('mcp-tokens.store'), [
        'name' => 'Client', 'can_edit' => $edit, 'can_run' => $run,
    ])->assertOk()->assertHeader('Cache-Control', 'no-store, private');

    return $response->viewData('token');
}

function hubRpc(string $token, string $method, array $params = []): TestResponse
{
    return test()->postJson(route('hub-mcp'), [
        'jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params,
    ], ['Authorization' => 'Bearer '.$token, 'MCP-Protocol-Version' => '2025-06-18']);
}

function hubTool(string $token, string $name, array $arguments = []): TestResponse
{
    return hubRpc($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
}

function hubGraph(string $answer = 'Ready'): array
{
    return [
        'start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['answer']],
        'answer' => ['id' => 'answer', 'subsystem' => 'set-fields', '_process_options' => [
            'keep_input' => true, 'values' => ['answer' => $answer],
        ]],
    ];
}

test('MCP tokens are personal, shown once, stored as hashes and revocable', function () {
    $this->get(route('mcp-tokens.index'))->assertRedirect(route('login'));
    $owner = User::factory()->create();
    $token = hubToken($owner);
    $row = DB::table('hub_mcp_tokens')->sole();
    expect($row->token_hash)->toBe(hash('sha256', $token))->and($row->owner_id)->toBe($owner->uuid);
    $this->get(route('connections.index'))->assertOk()->assertSee(route('mcp-tokens.index'));
    $this->get(route('mcp-tokens.index'))->assertOk()->assertSee('/api/mcp')->assertSee('Client')->assertDontSee($token)->assertDontSee($row->token_hash);
    $this->postJson(route('hub-mcp'), [])->assertUnauthorized()->assertHeader('WWW-Authenticate');
    hubRpc($row->token_hash, 'tools/list')->assertUnauthorized();
    $this->actingAs(User::factory()->create())->delete(route('mcp-tokens.destroy', $row->id))->assertNotFound();
    hubRpc($token, 'tools/list')->assertOk()->assertJsonCount(18, 'result.tools');
    $this->actingAs($owner)->delete(route('mcp-tokens.destroy', $row->id))->assertRedirect(route('mcp-tokens.index'));
    hubRpc($token, 'tools/list')->assertUnauthorized();
});

test('MCP negotiates Streamable HTTP and exposes only the tools granted to this token', function (bool $edit, bool $run) {
    $token = hubToken(User::factory()->create(), $edit, $run);
    $headers = ['Authorization' => 'Bearer '.$token];
    $this->postJson(route('hub-mcp'), [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize',
        'params' => ['protocolVersion' => '2025-06-18', 'clientInfo' => ['name' => 'test', 'version' => '1'], 'capabilities' => (object) []],
    ], $headers)->assertOk()->assertJsonPath('result.serverInfo.name', 'integration-hub')->assertJsonPath('result.protocolVersion', '2025-06-18');
    $this->postJson(route('hub-mcp'), ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $headers)->assertAccepted();
    $this->postJson(route('hub-mcp'), [], $headers + ['Origin' => 'https://untrusted.test'])->assertForbidden();
    $tools = hubRpc($token, 'tools/list')->assertOk()->json('result.tools');
    $tools = collect($tools)->keyBy('name');
    expect($tools->has('run_workflow'))->toBe($run)
        ->and($tools->has('create_workflow'))->toBe($edit)
        ->and($tools->has('preview_workflow'))->toBe($edit)
        ->and($tools->has('create_webhook'))->toBe($edit && $run)
        ->and($tools->has('restore_workflow_version'))->toBe($edit && $run)
        ->and($tools['validate_workflow']['annotations']['readOnlyHint'])->toBeTrue()
        ->and($tools->has('publish_workflow'))->toBe($edit && $run)
        ->and($tools['list_workflows']['annotations']['readOnlyHint'])->toBeTrue();
    if (! $edit) {
        hubTool($token, 'create_workflow', ['name' => 'Forbidden', 'nodes' => hubGraph()])->assertJsonPath('error.code', -32602);
    }
    hubTool($token, 'list_workflows', ['owner_id' => 'another'])->assertJsonPath('error.code', -32602);
    hubTool($token, 'get_workflow', ['flow_id' => 'invalid'])->assertJsonPath('error.code', -32602);
    $this->assertDatabaseCount('flow', 0);
})->with([[false, false], [true, false], [false, true]]);

test('MCP edits drafts with revision checks and only runs the publication with metering and idempotency', function () {
    $owner = User::factory()->create();
    $token = hubToken($owner);
    $created = hubTool($token, 'create_workflow', ['name' => 'Orders', 'nodes' => hubGraph(),
        'schedule_cron' => '0 9 * * *', 'schedule_timezone' => 'Europe/Moscow',
    ])->assertOk()->assertJsonPath('result.structuredContent.editor_revision', 1)->json('result.structuredContent');
    $id = ['flow_id' => $created['flow_id']];
    $input = $id + ['input' => ['message' => '  hello  ', 'empty' => ''], 'idempotency_key' => 'order-23'];
    hubTool($token, 'run_workflow', $input)->assertJsonPath('result.isError', true);
    hubTool($token, 'get_workflow', $id)->assertJsonPath('result.structuredContent.nodes.answer.subsystem', 'set-fields');
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 1, 'is_active' => true])
        ->assertJsonPath('result.structuredContent.published_version', 1);
    hubTool($token, 'update_workflow', $id + ['editor_revision' => 2, 'nodes' => hubGraph('Draft')])
        ->assertJsonPath('result.structuredContent.editor_revision', 3);
    hubTool($token, 'update_workflow', $id + ['editor_revision' => 2, 'name' => 'Stale'])->assertJsonPath('result.isError', true);
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 2, 'is_active' => true])->assertJsonPath('result.isError', true);
    hubTool($token, 'get_workflow', $id)->assertJsonPath('result.structuredContent.nodes.answer._process_options.values.answer', 'Draft')
        ->assertJsonPath('result.structuredContent.schedule_timezone', 'Europe/Moscow');
    hubTool($token, 'get_workflow', $id + ['published' => true])->assertJsonPath('result.structuredContent.nodes.answer._process_options.values.answer', 'Ready');
    $run = hubTool($token, 'run_workflow', $input)->assertJsonPath('result.structuredContent.output.answer', 'Ready')
        ->assertJsonPath('result.structuredContent.output.message', '  hello  ')->assertJsonPath('result.structuredContent.output.empty', '')
        ->assertJsonMissingPath('result.structuredContent.steps')->json('result.structuredContent.run_id');
    hubTool($token, 'run_workflow', $input)->assertJsonPath('result.structuredContent.run_id', $run);
    hubTool($token, 'run_workflow', array_replace($input, ['input' => ['other' => 1]]))->assertJsonPath('result.isError', true);
    hubTool($token, 'list_workflow_runs', $id)->assertJsonPath('result.structuredContent.runs.0.flow_version', 1)
        ->assertJsonPath('result.structuredContent.runs.0.run_id', $run)->assertDontSee('hello');
    $this->assertDatabaseCount('billing_usage', 1);
    $this->assertDatabaseHas('billing_usage', ['owner_id' => $owner->uuid, 'source' => 'mcp']);
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 3, 'is_active' => true])->assertJsonPath('result.structuredContent.published_version', 2);
    hubTool($token, 'run_workflow', $id + ['input' => (object) []])->assertJsonPath('result.structuredContent.output.answer', 'Draft');
});

test('MCP isolates owners across drafts, publications, history, runs and connection metadata', function () {
    $alice = User::factory()->create();
    $aliceToken = hubToken($alice);
    $connection = new ExternalConnection(['name' => 'Private CRM', 'kind' => 'http', 'endpoint' => 'https://secret.example', 'token' => 'private-key']);
    $connection->owner_id = $alice->uuid;
    $connection->save();
    $created = hubTool($aliceToken, 'create_workflow', ['name' => 'Private flow', 'nodes' => hubGraph()])->json('result.structuredContent');
    $id = ['flow_id' => $created['flow_id']];
    hubTool($aliceToken, 'publish_workflow', $id + ['editor_revision' => 1, 'is_active' => true])->assertJsonPath('result.isError', false);
    hubTool($aliceToken, 'run_workflow', $id + ['input' => (object) []])->assertJsonPath('result.structuredContent.status', 'success');
    $bobToken = hubToken(User::factory()->create());
    hubTool($bobToken, 'list_workflows')->assertJsonCount(0, 'result.structuredContent.workflows');
    hubTool($bobToken, 'list_connections')->assertJsonCount(0, 'result.structuredContent.connections');
    hubTool($aliceToken, 'list_connections', ['kind' => 'http'])->assertJsonPath('result.structuredContent.connections.0.id', $connection->id)
        ->assertDontSee('secret.example')->assertDontSee('private-key')->assertDontSee('owner_id');
    hubTool($aliceToken, 'list_workflows', ['query' => 'Private'])->assertJsonPath('result.structuredContent.workflows.0.flow_id', $created['flow_id']);
    foreach ([
        'get_workflow' => [], 'list_workflow_runs' => [], 'update_workflow' => ['editor_revision' => 2, 'name' => 'Other'],
        'publish_workflow' => ['editor_revision' => 2, 'is_active' => true], 'run_workflow' => ['input' => (object) []],
    ] as $tool => $arguments) {
        hubTool($bobToken, $tool, $id + $arguments)->assertJsonPath('result.isError', true)->assertDontSee('Private flow');
    }
    $this->assertDatabaseCount('workflow_runs', 1);
    expect(Flow::sole()->editor_revision)->toBe(2);
});

test('MCP redacts inline credentials in the editable graph and preserves them on a round trip', function () {
    $token = hubToken(User::factory()->create());
    $node = ['id' => 'notify', 'subsystem' => 'telegram-send', '_process_options' => ['bot-token' => 'very-private', 'chat_id' => 'initial']];
    $created = hubTool($token, 'create_workflow', ['name' => 'Notify', 'nodes' => ['notify' => $node]])->json('result.structuredContent');
    $id = ['flow_id' => $created['flow_id']];
    $nodes = hubTool($token, 'get_workflow', $id)->assertDontSee('very-private')
        ->assertJsonPath('result.structuredContent.nodes.notify._process_options.bot-token', '[REDACTED]')->json('result.structuredContent.nodes');
    $nodes['notify']['_process_options']['chat_id'] = 'edited';
    hubTool($token, 'update_workflow', $id + ['editor_revision' => 1, 'nodes' => $nodes])->assertJsonPath('result.isError', false);
    $this->get(route('flows.edit', $created['flow_id']))->assertViewHas('initial', fn ($initial) => $initial['notify']['_process_options'] === [
        'bot-token' => 'very-private', 'chat_id' => 'edited',
    ]);
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 2, 'is_active' => true])->assertJsonPath('result.isError', false);
    hubTool($token, 'get_workflow', $id)->assertDontSee('very-private');
    hubTool($token, 'run_workflow', $id + ['input' => (object) []])->assertJsonPath('result.isError', true)->assertDontSee('very-private');
    $this->assertDatabaseCount('billing_usage', 0);
});

test('MCP lists paginated editor metadata, validates graphs, and leaves invalid drafts uncommitted', function () {
    $token = hubToken(User::factory()->create());
    $first = hubTool($token, 'list_subsystems', ['limit' => 1])->assertJsonPath('result.structuredContent.next_page', 2)
        ->json('result.structuredContent.subsystems.0.id');
    $second = hubTool($token, 'list_subsystems', ['limit' => 1, 'page' => 2])->json('result.structuredContent.subsystems.0.id');
    $both = hubTool($token, 'list_subsystems', ['limit' => 2])->json('result.structuredContent.subsystems');
    expect(array_column($both, 'id'))->toBe([$first, $second]);
    hubTool($token, 'get_subsystem', ['subsystem' => 'set-fields'])->assertJsonPath('result.structuredContent.options.values.type', 'array');
    hubTool($token, 'get_subsystem', ['subsystem' => 'missing'])->assertJsonPath('result.isError', true);
    hubTool($token, 'list_workflows', ['limit' => 500])->assertJsonPath('error.code', -32602);
    $graph = hubGraph();
    $graph['answer']['next'] = ['start'];
    hubTool($token, 'create_workflow', ['name' => 'Cycle', 'nodes' => $graph])->assertJsonPath('result.isError', true);
    hubTool($token, 'create_workflow', ['name' => 'Bad schedule', 'nodes' => hubGraph(), 'schedule_cron' => 'invalid'])->assertJsonPath('result.isError', true);
    $this->assertDatabaseCount('flow', 0);
});

test('the PHP MCP client can discover the server and use its tool schemas over HTTP', function () {
    $token = hubToken(User::factory()->create());
    $http = new HttpClient(['handler' => function (RequestInterface $request): FulfilledPromise {
        $headers = array_map(fn (array $values): string => implode(', ', $values), $request->getHeaders());
        $response = $this->call($request->getMethod(), (string) $request->getUri(),
            server: $this->transformHeadersToServerVars($headers), content: (string) $request->getBody());

        return new FulfilledPromise(new Response($response->getStatusCode(), $response->headers->all(), $response->getContent()));
    }]);
    $client = Client::builder()->setClientInfo('test', '1.0')->setMaxRetries(0)->build();
    try {
        $client->connect(new HttpTransport(route('hub-mcp'), ['Authorization' => 'Bearer '.$token], httpClient: $http));
        expect($client->listTools()->tools)->toHaveCount(18);
        $result = $client->callTool('create_workflow', ['name' => 'Via SDK', 'nodes' => hubGraph()]);
        expect($result->isError)->toBeFalse()
            ->and($result->structuredContent['flow_id'])->toBe(Flow::sole()->id)
            ->and($client->callTool('list_workflows')->structuredContent['workflows'][0]['name'])->toBe('Via SDK');
    } finally {
        $client->disconnect();
    }
});

test('MCP reports a failed step without exposing run payloads and never executes an inactive publication', function () {
    $token = hubToken(User::factory()->create());
    $child = hubTool($token, 'create_workflow', ['name' => 'Inactive', 'nodes' => hubGraph()])->json('result.structuredContent.flow_id');
    hubTool($token, 'publish_workflow', ['flow_id' => $child, 'editor_revision' => 1, 'is_active' => false])
        ->assertJsonPath('result.structuredContent.published_active', false);
    hubTool($token, 'run_workflow', ['flow_id' => $child, 'input' => (object) []])->assertJsonPath('result.isError', true);
    $this->assertDatabaseCount('workflow_runs', 0);
    $parent = hubTool($token, 'create_workflow', ['name' => 'Parent', 'nodes' => [
        'child' => ['id' => 'child', 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $child]],
    ]])->json('result.structuredContent.flow_id');
    hubTool($token, 'validate_workflow', ['flow_id' => $parent])->assertJsonPath('result.isError', true);
    hubTool($token, 'publish_workflow', ['flow_id' => $parent, 'editor_revision' => 1, 'is_active' => true])
        ->assertJsonPath('result.structuredContent.published_active', true);
    $run = hubTool($token, 'run_workflow', ['flow_id' => $parent, 'input' => ['sensitive' => 'payload-value']])
        ->assertJsonPath('result.isError', true)->assertJsonPath('result.structuredContent.status', 'failed')
        ->assertJsonPath('result.structuredContent.failed_node_id', 'child')->assertDontSee('payload-value')
        ->json('result.structuredContent.run_id');
    hubTool($token, 'get_run_details', ['run_id' => $run])->assertJsonPath('result.structuredContent.failed_node_id', 'child')
        ->assertJsonStructure(['result' => ['structuredContent' => ['steps' => [['id', 'error']]]]])->assertDontSee('payload-value');
    $this->assertDatabaseCount('workflow_runs', 1);
});

test('MCP shows a single iteration step with child runs and failed indices without exposing the items', function () {
    $token = hubToken(User::factory()->create());
    $publish = function (string $name, array $nodes) use ($token): string {
        $id = hubTool($token, 'create_workflow', compact('name', 'nodes'))->json('result.structuredContent.flow_id');
        hubTool($token, 'publish_workflow', ['flow_id' => $id, 'editor_revision' => 1, 'is_active' => true])
            ->assertJsonPath('result.structuredContent.published_active', true);

        return $id;
    };
    $child = $publish('File', hubGraph());
    $parent = $publish('Attachments', [
        'files' => ['id' => 'files', 'subsystem' => 'run-workflow', '_process_options' => [
            'flow_id' => $child, 'for_each' => true, 'result_path' => 'item.id', 'on_item_error' => 'continue',
        ]],
    ]);
    $run = hubTool($token, 'run_workflow', ['flow_id' => $parent, 'input' => ['items' => [['id' => 'private-file'], ['missing' => true]]]])
        ->assertJsonPath('result.structuredContent.output.results', ['private-file', null])
        ->json('result.structuredContent.run_id');

    hubTool($token, 'get_run_details', ['run_id' => $run])
        ->assertJsonCount(1, 'result.structuredContent.steps')
        ->assertJsonCount(2, 'result.structuredContent.steps.0.child_run_ids')
        ->assertJsonPath('result.structuredContent.steps.0.failed_indices', [1])
        ->assertDontSee('private-file');
});

test('new MCP tokens default to read access and cannot use live or draft tools by name', function () {
    $token = $this->actingAs(User::factory()->create())->post(route('mcp-tokens.store'), ['name' => 'Reader'])
        ->assertOk()->viewData('token');
    hubRpc($token, 'tools/list')->assertJsonCount(11, 'result.tools');
    foreach (['create_workflow', 'update_workflow', 'run_workflow', 'publish_workflow', 'preview_workflow', 'create_webhook', 'restore_workflow_version'] as $name) {
        hubTool($token, $name)->assertJsonPath('error.code', -32602);
    }
    hubRpc($token, 'ping')->assertJsonPath('id', 7);
    $this->postJson(route('hub-mcp'), ['payload' => str_repeat('a', 1048576)], ['Authorization' => 'Bearer '.$token])
        ->assertStatus(413);
});

test('MCP validates and previews its examples with branching and simulated external errors without live calls', function () {
    Http::preventStrayRequests();
    $token = hubToken(User::factory()->create(), run: false);
    hubTool($token, 'get_workflow_schema')->assertJsonPath('result.structuredContent.nodes.maxProperties', 200);
    [$order, $lookup] = hubTool($token, 'get_workflow_examples')->assertJsonCount(2, 'result.structuredContent.examples')
        ->json('result.structuredContent.examples');
    $graph = ['nodes' => $order['nodes']];
    hubTool($token, 'validate_workflow', $graph)->assertJsonPath('result.structuredContent.valid', true)
        ->assertJsonPath('result.structuredContent.start', 'start');
    hubTool($token, 'validate_workflow', $graph + ['schedule_cron' => 'bad'])->assertJsonPath('result.isError', true);
    hubTool($token, 'validate_workflow', [])->assertJsonPath('result.isError', true);
    $loop = $graph;
    $loop['nodes']['regular']['next'] = ['route'];
    hubTool($token, 'validate_workflow', $loop)->assertJsonPath('result.isError', true);
    hubTool($token, 'preview_workflow', $graph + ['input' => $order['input']])
        ->assertJsonPath('result.structuredContent.output', ['order_id' => 'A42', 'priority' => true]);
    hubTool($token, 'preview_workflow', $graph + ['input' => ['order' => ['id' => 1, 'amount' => 50]]])
        ->assertJsonPath('result.structuredContent.output.priority', false);
    hubTool($token, 'validate_workflow', ['nodes' => $lookup['nodes']])->assertJsonPath('result.isError', true);
    $preview = ['nodes' => $lookup['nodes'], 'input' => $lookup['input']];
    hubTool($token, 'preview_workflow', $preview)->assertJsonPath('result.isError', true);
    hubTool($token, 'preview_workflow', $preview + ['samples' => $lookup['samples']])
        ->assertJsonPath('result.structuredContent.steps.0.handled', true)->assertJsonPath('result.structuredContent.output.status', 503);
    hubTool($token, 'preview_workflow', $preview + ['samples' => ['lookup' => ['response' => 42]]])
        ->assertJsonPath('result.structuredContent.steps.0.simulated', true)->assertJsonPath('result.structuredContent.output.order', 42);
    $this->assertDatabaseCount('workflow_runs', 0);
    $this->assertDatabaseCount('flow', 0);
    Http::assertNothingSent();
});

test('MCP restores a publication as a new version with optimistic locking and preserves the draft', function () {
    $token = hubToken(User::factory()->create());
    $id = ['flow_id' => hubTool($token, 'create_workflow', ['name' => 'Orders', 'nodes' => hubGraph('One')])
        ->json('result.structuredContent.flow_id')];
    hubTool($token, 'validate_workflow', $id)->assertJsonPath('result.structuredContent.valid', true);
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 1, 'is_active' => true])->assertJsonPath('result.isError', false);
    hubTool($token, 'update_workflow', $id + ['editor_revision' => 2, 'nodes' => hubGraph('Two')]);
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 3, 'is_active' => false]);
    hubTool($token, 'update_workflow', $id + ['editor_revision' => 4, 'nodes' => hubGraph('Three')]);
    hubTool($token, 'list_workflow_versions', $id)->assertJsonCount(2, 'result.structuredContent.versions')
        ->assertJsonPath('result.structuredContent.versions.0.version', 2)->assertDontSee('definition');
    hubTool($token, 'get_workflow', $id + ['version' => 1])->assertJsonPath('result.structuredContent.selected_version', 1)
        ->assertJsonPath('result.structuredContent.nodes.answer._process_options.values.answer', 'One');
    hubTool($token, 'restore_workflow_version', $id + ['editor_revision' => 4, 'version' => 1])->assertJsonPath('result.isError', true);
    hubTool($token, 'restore_workflow_version', $id + ['editor_revision' => 5, 'version' => 1])
        ->assertJsonPath('result.structuredContent.editor_revision', 6)->assertJsonPath('result.structuredContent.has_draft', true)
        ->assertJsonPath('result.structuredContent.published_version', 3)->assertJsonPath('result.structuredContent.published_active', true);
    hubTool($token, 'list_workflow_versions', $id)->assertJsonPath('result.structuredContent.versions.0.restored_from', 1);
    hubTool($token, 'preview_workflow', $id + ['input' => (object) []])->assertJsonPath('result.structuredContent.output.answer', 'Three');
    hubTool($token, 'run_workflow', $id + ['input' => (object) []])->assertJsonPath('result.structuredContent.output.answer', 'One');
});

test('MCP exposes visit details only to the owner and omits the audit and payload', function () {
    $token = hubToken(User::factory()->create());
    $nodes = hubGraph();
    $nodes['answer']['next'] = ['audit'];
    $nodes['audit'] = ['id' => 'audit', 'subsystem' => 'workflow-audit'];
    $id = ['flow_id' => hubTool($token, 'create_workflow', ['name' => 'Audit', 'nodes' => $nodes])
        ->json('result.structuredContent.flow_id')];
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 1, 'is_active' => true]);
    $run = hubTool($token, 'run_workflow', $id + ['input' => ['record' => ['secret' => 'never-send']]])
        ->assertJsonPath('result.structuredContent.status', 'success')->json('result.structuredContent.run_id');
    $result = hubTool($token, 'get_run_details', ['run_id' => $run])->assertJsonCount(3, 'result.structuredContent.steps')
        ->assertJsonPath('result.structuredContent.steps.2.id', 'audit')->assertJsonMissingPath('result.structuredContent.steps.2.audit')
        ->assertDontSee('never-send')->assertDontSee('Ready')->json('result.structuredContent.steps.0');
    expect($result['started_at'])->not->toBeNull()->and($result['finished_at'])->not->toBeNull();
    $other = hubToken(User::factory()->create());
    hubTool($other, 'get_run_details', ['run_id' => $run])->assertJsonPath('result.isError', true);
    foreach (['validate_workflow' => [], 'preview_workflow' => ['input' => (object) []], 'list_workflow_versions' => [],
        'restore_workflow_version' => ['editor_revision' => 2, 'version' => 1], 'create_webhook' => ['editor_revision' => 2]] as $name => $args) {
        hubTool($other, $name, $id + $args)->assertJsonPath('result.isError', true);
    }
});

test('a webhook key is privately claimed once, expires and is rotated only on request', function () {
    $owner = User::factory()->create();
    $token = hubToken($owner);
    $id = ['flow_id' => hubTool($token, 'create_workflow', ['name' => 'Orders', 'nodes' => hubGraph()])->json('result.structuredContent.flow_id')];
    hubTool($token, 'create_webhook', $id + ['editor_revision' => 1])->assertJsonPath('result.isError', true);
    hubTool($token, 'publish_workflow', $id + ['editor_revision' => 1, 'is_active' => true]);
    $args = $id + ['editor_revision' => 2];
    $response = hubTool($token, 'create_webhook', $args)->assertJsonPath('result.isError', false);
    hubTool($token, 'get_workflow', $id)->assertJsonPath('result.structuredContent.has_webhook', true)
        ->assertDontSee(Flow::sole()->webhook_token_hash);
    $url = $response->json('result.structuredContent.claim_url');
    $endpoint = $response->json('result.structuredContent.webhook_url');
    expect($endpoint)->toBe(route('flows.webhook', $id['flow_id']));
    hubTool($token, 'create_webhook', $args)->assertJsonPath('result.isError', true);
    $this->actingAs(User::factory()->create())->post($url)->assertNotFound();
    $this->actingAs($owner)->get($url)->assertOk()->assertViewHas('token', null);
    $key = $this->post($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->viewData('token');
    expect($key)->toHaveLength(64)->and(Flow::sole()->webhook_token_hash)->toBe(hash('sha256', $key));
    $response->assertDontSee($key);
    $this->post($url)->assertGone();
    $this->postJson($endpoint, ['order' => 42], ['Authorization' => 'Bearer '.$key])->assertOk()->assertJsonPath('output.answer', 'Ready');
    $rotate = $args + ['replace' => true];
    $first = hubTool($token, 'create_webhook', $rotate)->json('result.structuredContent.claim_url');
    $this->postJson($endpoint, ['order' => 43], ['Authorization' => 'Bearer '.$key])->assertNotFound();
    $second = hubTool($token, 'create_webhook', $rotate)->json('result.structuredContent.claim_url');
    $this->post($first)->assertGone();
    $this->travel(11)->minutes();
    $this->post($second)->assertGone();
});
