<?php

use App\Models\User;
use App\Workflows\ConversationContext;
use App\Workflows\EscalationWorkflow;
use App\Workflows\WorkflowPublications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Jira\JiraOperation;
use professionalweb\IntegrationHub\Jira\Services\JiraApi;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->actingAs($this->owner = User::factory()->create());
    config(['workflows.integration_operators' => [$this->owner->uuid]]);
    $connection = function ($kind, $endpoint, $token = null) {
        $connection = new ExternalConnection(compact('kind', 'endpoint', 'token') + ['name' => $kind]);
        $connection->owner_id = $this->owner->uuid;
        $connection->save();

        return $connection;
    };
    $this->jira = $connection('jira', 'https://jira.example.test', 'agent@example.test:test-token');
    $api = $connection('http', 'https://facts.example.test');
    $this->bindings = ['jira_connection' => $this->jira->id, 'file_hosts' => ['files.example.test'], 'tools' => []];
    foreach (['get_player_info', 'check_deposits', 'check_withdrawals', 'get_transaction_info'] as $tool) {
        $this->bindings['tools'][$tool] = ['connection_id' => $api->id, 'method' => 'GET', 'path' => $tool];
    }
    Http::preventStrayRequests();
});

test('an owner can install an unbound private draft twice and then publish the bound graph', function () {
    $this->artisan('workflow:install-escalation', ['owner' => $this->owner->uuid])->assertSuccessful();
    $this->artisan('workflow:install-escalation', ['owner' => $this->owner->uuid])->assertSuccessful();
    expect(Flow::sole()->is_active)->toBeFalsy();
    $this->post(route('flows.escalation'))->assertRedirect(route('flows.edit', Flow::sole()));
    $flow = Flow::sole();
    $draft = app(WorkflowPublications::class)->editing($flow)['nodes'];
    $draft['c_init']['_ui']['label'] = 'Начало личного процесса';
    $this->put(route('flows.update', $flow), ['name' => 'Эскалация в Jira', 'publication_action' => 'draft', 'editor_revision' => 1, 'flow_data' => json_encode($draft)])->assertSessionHasNoErrors();
    $nodes = app(EscalationWorkflow::class)->definition($this->owner->uuid, $this->bindings, true);
    expect($nodes['h_dep']['subsystem'])->toBe('send-data')->and($nodes['h_create']['subsystem'])->toBe('jira-create-issue');
    $file = tempnam(sys_get_temp_dir(), 'jira-bindings');
    try {
        file_put_contents($file, json_encode($this->bindings));
        $this->artisan('workflow:install-escalation', ['owner' => $this->owner->uuid, '--bindings' => $file, '--publish' => true])->assertSuccessful();
    } finally {
        unlink($file);
    }
    expect(Flow::sole()->is_active)->toBeTruthy();
    expect(Flow::sole()->data['c_init']['_ui']['label'])->toBe('Начало личного процесса');
    Http::assertNothingSent();
});

test('the full escalation survives a lost Jira creation response and reports partial attachment failure', function () {
    config(['integration-hub-ai.ai-local.base_url' => 'https://model.example.test/v1']);
    $nodes = app(EscalationWorkflow::class)->definition($this->owner->uuid, $this->bindings, true);
    $this->post(route('flows.store'), ['name' => 'Эскалация', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $token = $this->postJson(route('flows.webhook-token', $flow->id))->json('token');
    $hook = route('flows.webhook', $flow->id);
    $files = ['https://files.example.test/good.png', 'https://files.example.test/bad.png'];
    $calls = ['post' => 0, 'search' => 0, 'upload' => 0, 'facts' => 0];
    $label = null;
    $model = [
        ['department' => 'Payments', 'summary' => 'Не зачислен депозит', 'files' => $files],
        ['verdict' => 'correct', 'missingList' => [], 'reason' => 'Проверено'],
        ['intent' => 'create'], ['issue_type_id' => '10', 'ambiguous' => false],
        ['intent' => 'create'],
    ];
    Http::fake(function (Request $request) use (&$calls, &$label, &$model, $files) {
        $url = $request->url();
        if (str_contains($url, 'model.example.test')) {
            expect($request['temperature'])->toBe(0.1);

            return Http::response(['choices' => [['message' => ['content' => json_encode(array_shift($model), JSON_UNESCAPED_UNICODE)]]]]);
        }
        if (str_contains($url, 'facts.example.test')) {
            $calls['facts']++;

            return Http::response(['player' => '123', 'status' => 'ok']);
        }
        if (in_array($url, $files, true)) {
            expect($request->hasHeader('Authorization'))->toBeFalse();

            return Http::response('png', $url === $files[0] ? 200 : 404);
        }
        expect($request->hasHeader('Authorization', 'Basic '.base64_encode('agent@example.test:test-token')))->toBeTrue();
        if (str_ends_with($url, '/search/jql')) {
            $calls['search']++;
            $found = $calls['post'] && $calls['search'] >= 3;
            if ($label) {
                expect($request['jql'])->toContain($label);
            }

            return Http::response(['issues' => $found ? [['key' => 'PAY-42']] : []]);
        }
        if (str_contains($url, '/issuetypes/10')) {
            return Http::response(['fields' => [
                ['fieldId' => 'summary', 'name' => 'Summary', 'required' => true],
                ['fieldId' => 'customfield_123', 'name' => 'Регион', 'required' => true, 'schema' => ['type' => 'string']],
            ]]);
        }
        if (str_contains($url, '/issuetypes')) {
            return Http::response(['issueTypes' => [['id' => '10', 'name' => 'Incident']]]);
        }
        if (str_ends_with($url, '/issue')) {
            $calls['post']++;
            $state = json_decode(Crypt::decryptString(DB::table('workflow_conversations')->sole()->state), true);
            expect($state['esc_create_state'])->toBe('creating')
                ->and($request['fields']['customfield_123'])->toBe('Москва');
            $label = 'esc-'.$state['esc_escalation_id'];
            expect($request['fields']['labels'])->toContain($label);

            return Http::failedConnection()($request);
        }
        if (str_ends_with($url, '/PAY-42/attachments')) {
            $calls['upload']++;
            expect($request->isMultipart())->toBeTrue();

            return Http::response([['id' => '1']]);
        }
        throw new LogicException("Unexpected external call: {$url}");
    });
    $turn = function (string $query, string $key, array $extra = []) use ($hook, $token) {
        return $this->withToken($token)->postJson($hook, $extra + ['chat_id' => 'test-chat', 'query' => $query], ['Idempotency-Key' => $key])->assertOk()->json('output.reply');
    };
    $first = $turn('Проверьте депозит', '1', ['player_id' => '123', 'wl_slug' => 'brand', 'operator_email' => 'agent@example.test', 'transcript' => 'Платёж не зачислен']);
    expect($first)->not->toBeEmpty()->and($calls['facts'])->toBe(3);
    expect($turn('Создать тикет', '2'))->toContain('Регион');
    expect($turn('Москва', '3'))->not->toContain('/browse/');
    $reply = $turn('Проверить ещё раз', '4');
    expect($reply)->toContain('/browse/PAY-42', $files[1])->not->toContain($files[0])
        ->and($turn('Проверить ещё раз', '4'))->toBe($reply);
    expect($turn('Создать тикет', '5'))->toContain('/browse/PAY-42')
        ->and($calls['post'])->toBe(1)->and($calls['upload'])->toBe(1);
    $history = $this->getJson(route('flows.runs', $flow->id))->assertOk()->json();
    expect(collect($history)->flatMap(fn ($run) => $run['steps'])->pluck('audit.issue_key')->filter()->all())->toContain('PAY-42');
})->skip(fn () => ! env('IHUB_TEST_SANDBOX'), 'Requires local Python sandbox image');

test('the preview and published workflow expose HTTP failures only on the configured exit', function () {
    $nodes = [
        'api' => ['id' => 'api', 'subsystem' => 'send-data', 'next' => ['ok', 'handled'],
            '_process_options' => ['method' => 'GET', 'url' => 'https://example.test/lookup'],
            'condition' => [['operation' => 'on-error', 'result' => ['handled']]]],
        'ok' => ['id' => 'ok', 'subsystem' => 'condition'],
        'handled' => ['id' => 'handled', 'subsystem' => 'condition', '_mapping' => ['api.status_code' => 'code', 'api.body' => 'detail']],
    ];
    $sample = ['_simulate_error' => true, 'status_code' => 422, 'body' => 'missing field'];
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'samples' => ['api' => $sample], 'input' => []])
        ->assertOk()->assertJsonPath('output.code', 422)->assertJsonPath('steps.0.handled', true);
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'samples' => ['api' => ['response' => 'ok']], 'input' => []])
        ->assertOk()->assertJsonPath('steps.1.id', 'ok');
    $this->post(route('flows.store'), ['flow_data' => json_encode($nodes), 'is_active' => true, 'name' => 'Ошибка'])->assertSessionHasNoErrors();
    Http::fake(['*' => Http::response('missing field', 422)]);
    $this->postJson(route('flows.run', Flow::sole()), ['input' => []])->assertOk()
        ->assertJsonPath('status', 'success')->assertJsonPath('output.detail', 'missing field')->assertJsonPath('output.code', 422);
});

test('an unavailable backoffice tells the operator how to continue and refuses ticket creation', function () {
    config(['integration-hub-ai.ai-local.base_url' => 'https://model.example.test/v1']);
    $nodes = app(EscalationWorkflow::class)->definition($this->owner->uuid, $this->bindings, true);
    $this->post(route('flows.store'), ['name' => 'Поддержка', 'is_active' => true, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $this->get(route('flows.conversation', $flow))->assertOk()->assertSee('ID игрока');
    $this->get(route('flows.edit', $flow))->assertOk()->assertSee(route('flows.conversation', $flow));
    Http::fake([
        'https://model.example.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '{"department":"Payments","summary":"Депозит не зачислен"}']]]])
            ->push(['choices' => [['message' => ['content' => '{"intent":"create"}']]]]),
        'https://facts.example.test/*' => Http::response(['reason' => 'service unavailable'], 503),
    ]);
    $input = ['chat_id' => 'bo-chat', 'player_id' => '123', 'operator_email' => 'owner@example.test', 'wl_slug' => 'wl', 'transcript' => str_repeat('я', 90000)];
    $url = route('flows.message', $flow);
    $this->postJson($url, $input + ['query' => 'Проверьте платёж'], ['Idempotency-Key' => 'turn1'])->assertOk();
    $result = $this->postJson($url, $input + ['query' => 'создать'], ['Idempotency-Key' => 'turn2'])->assertOk()->json();
    expect($result['output']['reply'])->toContain('Create Jira ticket');
    $this->postJson($url, $input + ['query' => 'создать'], ['Idempotency-Key' => 'turn2'])->assertExactJson($result);
    Http::assertSentCount(3);
    $this->actingAs(User::factory()->create())->get(route('flows.conversation', $flow))->assertNotFound();
})->skip(fn () => ! env('IHUB_TEST_SANDBOX'), 'Requires local Python sandbox image');

test('Jira Basic credentials are scoped to the account and endpoint when rotated', function () {
    $fields = ['name' => 'Support', 'kind' => 'jira', 'endpoint' => 'https://1.1.1.1', 'auth_mode' => 'basic', 'jira_email' => 'a@example.test'];
    $this->post(route('connections.store'), $fields + ['password' => 'secret-A'])->assertSessionHasNoErrors();
    $connection = ExternalConnection::where('name', 'Support')->sole();
    $this->get(route('connections.edit', $connection))->assertOk()->assertDontSee('secret-A');
    $this->put(route('connections.update', $connection), array_replace($fields, ['jira_email' => 'b@example.test']))->assertSessionHasErrors('password');
    $this->put(route('connections.update', $connection), array_replace($fields, ['endpoint' => 'https://1.0.0.1']))->assertSessionHasErrors('password');
    expect($connection->fresh()->authHeaders())->toBe(['Authorization' => 'Basic '.base64_encode('a@example.test:secret-A')]);
});

test('publishing an escalation with an iteration uses the active child upload settings', function () {
    $child = $this->get(route('flows.create', ['iteration' => 'jira']))->assertOk()->viewData('initial');
    $child['upload']['_process_options'] = ['connection_id' => $this->jira->id, 'allowed_hosts' => 'images.example.test'];
    $this->post(route('flows.store'), ['name' => 'Upload', 'is_active' => 1, 'flow_data' => json_encode($child)])->assertSessionHasNoErrors();
    $upload = Flow::sole();
    $nodes = app(EscalationWorkflow::class)->definition($this->owner->uuid, $this->bindings, true);
    $nodes['it_attach']['subsystem'] = 'run-workflow';
    $nodes['it_attach']['_process_options'] = ['flow_id' => $upload->id, 'for_each' => true, 'result_path' => 'results.0', 'on_item_error' => 'continue'];
    $nodes['it_attach']['_mapping']['read_it_attach.state.esc_files'] = 'items';
    $fields = ['name' => 'Escalation', 'is_active' => 1, 'flow_data' => json_encode($nodes)];
    $this->post(route('flows.store'), $fields)->assertSessionHasNoErrors();
    $parent = Flow::where('name', 'Escalation')->sole();
    $saved = app(WorkflowPublications::class)->editing($parent)['nodes'];
    expect($saved['settings']['_process_options']['map']['FILES_ALLOWED_HOSTS'])->toBe('images.example.test')
        ->and($saved['it_attach']['next'])->toBe($nodes['it_attach']['next'])
        ->and($saved['it_attach']['condition'])->toBe($nodes['it_attach']['condition']);

    $other = $this->jira->replicate();
    $other->name = 'Other Jira';
    $other->save();
    $child['upload']['_process_options']['connection_id'] = $other->id;
    $this->put(route('flows.update', $upload), ['name' => 'Upload', 'is_active' => 1, 'publication_action' => 'publish', 'flow_data' => json_encode($child)])
        ->assertSessionHasNoErrors();
    $this->put(route('flows.update', $parent), $fields + ['publication_action' => 'publish'])->assertSessionHasErrors('flow_data');
    $upload->update(['is_active' => false]);
    $this->put(route('flows.update', $parent), $fields + ['publication_action' => 'publish'])->assertSessionHasErrors('flow_data');
    Http::assertNothingSent();
});

test('one iteration block collects Jira upload results for a ticket in file order', function () {
    Http::fake([
        'https://files.example.test/good.png' => Http::response('image'),
        'https://files.example.test/bad.png' => Http::response('', 404),
        'https://jira.example.test/rest/api/2/issue/PAY-1/attachments' => Http::response([], 200),
    ]);
    $child = $this->get(route('flows.create', ['iteration' => 'jira']))->assertOk()->viewData('initial');
    $child['upload']['_process_options'] = ['connection_id' => $this->jira->id, 'allowed_hosts' => 'files.example.test'];
    $this->post(route('flows.store'), ['name' => 'Upload', 'is_active' => 1, 'flow_data' => json_encode($child)])->assertSessionHasNoErrors();
    $call = ['id' => 'it_attach', 'subsystem' => 'run-workflow',
        '_process_options' => ['flow_id' => Flow::sole()->id, 'for_each' => true, 'result_path' => 'results.0'],
        '_mapping' => ['original.files' => 'items', 'original.issue_key' => 'issue_key']];
    $this->post(route('flows.store'), ['name' => 'Ticket', 'is_active' => 1, 'flow_data' => json_encode(['it_attach' => $call])])->assertSessionHasNoErrors();
    $files = ['https://files.example.test/bad.png', 'https://files.example.test/good.png'];
    $this->postJson(route('flows.run', Flow::where('name', 'Ticket')->sole()), ['input' => ['issue_key' => 'PAY-1', 'files' => $files]])
        ->assertOk()->assertJsonPath('status', 'success')->assertJsonCount(1, 'steps')->assertJsonCount(2, 'steps.0.child_run_ids')
        ->assertJsonPath('output.results', ['FAIL:'.$files[0], 'OK:'.$files[1]]);
    Http::assertSentCount(3);
});

test('attachment downloads enforce the configured host list and keep other files independent', function () {
    Http::fake([
        'https://files.example.test/redirect' => Http::response('', 302, ['Location' => 'https://other.example.test']),
        'https://files.example.test/good' => Http::response('contents'),
        'https://jira.example.test/*' => Http::response([], 200),
    ]);
    $api = new JiraApi($this->jira);
    $urls = ['https://files.example.test/redirect', 'https://other.example.test/x', 'https://files.example.test/good'];
    expect($api->execute(JiraOperation::Attach, ['issue_key' => 'PAY-1', 'files' => $urls], ['allowed_hosts' => 'files.example.test'])['results'])
        ->toBe(['FAIL:'.$urls[0], 'FAIL:'.$urls[1], 'OK:'.$urls[2]]);
    Http::assertSentCount(3);
});

test('a new run recovers a ticket after the previous executor stopped at the durable checkpoint', function () {
    $nodes = app(EscalationWorkflow::class)->definition($this->owner->uuid, $this->bindings, true);
    $this->post(route('flows.store'), ['name' => 'Recovery', 'is_active' => true, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $input = ['chat_id' => 'restarted', 'query' => 'повторить'];
    $id = (string) Str::uuid();
    $conversation = ConversationContext::forInput($flow, $input);
    $conversation->withTurn(function () use ($conversation, $id) {
        $state = ['esc_escalation_id' => $id, 'esc_create_state' => 'creating', 'esc_post_at' => time() - 121];
        $conversation->apply('save-context', ['state' => $state]);
        $conversation->commit();

        return [];
    });
    Http::fake(['https://jira.example.test/rest/api/2/search/jql' => Http::response(['issues' => [['key' => 'PAY-99']]])]);
    $this->postJson(route('flows.run', $flow), ['input' => $input])
        ->assertOk()->assertJsonPath('output.reply', 'Тикет в Jira: https://jira.example.test/browse/PAY-99');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['jql'] === 'labels = "esc-'.$id.'"');
})->skip(fn () => ! env('IHUB_TEST_SANDBOX'), 'Requires local Python sandbox image');
