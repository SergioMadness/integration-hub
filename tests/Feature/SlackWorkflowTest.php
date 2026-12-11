<?php

use App\Models\User;
use App\Workflows\WorkflowIntegrationAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Messenger\Services\SlackClient;
use professionalweb\IntegrationHub\Messenger\SlackOperation;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['can_use_own_connections' => true]));
    $this->post(route('connections.store'), [
        'name' => 'Команда', 'kind' => 'slack', 'auth_mode' => 'bearer', 'password' => 'slack-test-token',
        'endpoint' => 'https://example.org',
    ])->assertSessionHasNoErrors();
    $this->connection = ExternalConnection::sole();
    $this->node = fn (string $id, string $type, array $options = [], array $next = [], array $mapping = []) => [
        'id' => $id, 'subsystem' => $type, 'next' => $next, '_mapping' => $mapping,
        '_process_options' => ['connection_id' => $this->connection->id] + $options,
    ];
    $this->runFlow = function (array $nodes, array $input = []) {
        $this->post(route('flows.store'), ['name' => 'Slack', 'is_active' => 1, 'flow_data' => json_encode($nodes)])
            ->assertSessionHasNoErrors();

        return $this->postJson(route('flows.run', Flow::sole()), ['input' => $input])->assertOk();
    };
});

test('Slack operations use the owner’s connection in both the editor and the deployment catalog', function () {
    $this->get(route('connections.create'))->assertOk()->assertSee('Bot User OAuth Token');
    $catalog = $this->getJson(route('api.subsystems.index'))->assertOk()->assertDontSee('slack-test-token')->collect()->keyBy('id');
    $deployment = json_decode(file_get_contents(base_path('scripts/deployment_catalog.json')), true)['messenger']['operations'];
    expect($this->connection->endpoint)->toBe(SlackClient::ENDPOINT);
    foreach (SlackOperation::cases() as $operation) {
        $block = $catalog[$operation->value];
        expect($block['module']['id'])->toBe('messenger')
            ->and($block['options']['connection_id']['choices'])->toBe([$this->connection->id => 'Команда'])
            ->and($deployment)->toContain($operation->value);
    }
    $this->actingAs(User::factory()->create());
    $node = ($this->node)('send', 'slack-send-message');
    $this->getJson(route('api.subsystems.index'))->assertOk()->assertDontSee($this->connection->id);
    $this->postJson(route('flows.preview'), ['nodes' => ['send' => $node], 'input' => []])->assertUnprocessable();

    config(['deployment.enabled' => true, 'deployment.operations' => ['slack-send-message' => 'delivery']]);
    expect(WorkflowIntegrationAccess::connectionKind('slack-send-message', []))->toBe('slack')
        ->and(WorkflowIntegrationAccess::connectionKind('slack-delete-message', []))->toBeNull();
    Http::assertNothingSent();
});

test('a saved flow opens a DM, posts an image, replies and edits the reply by its own timestamp', function () {
    $parent = '1743000000.000010';
    $reply = '1743000000.001020';
    $block = ['type' => 'section', 'text' => ['type' => 'plain_text', 'text' => 'Готово']];
    Http::fake([
        SlackClient::ENDPOINT.'/conversations.open' => Http::response(['ok' => true, 'channel' => ['id' => 'D123']]),
        SlackClient::ENDPOINT.'/chat.postMessage' => Http::sequence()
            ->push(['ok' => true, 'channel' => 'D123', 'ts' => $parent])
            ->push(['ok' => true, 'channel' => 'D123', 'ts' => $reply]),
        SlackClient::ENDPOINT.'/chat.update' => Http::response(['ok' => true, 'channel' => 'D123', 'ts' => $reply]),
    ]);
    $node = $this->node;
    ($this->runFlow)([
        'dm' => $node('dm', 'slack-open-dm', ['users' => 'U123'], ['send']),
        'send' => $node('send', 'slack-send-message', ['text' => 'Отчёт', 'image_url' => 'https://example.org/graph.png', 'alt_text' => 'График'], ['reply']),
        'reply' => $node('reply', 'slack-reply-in-thread', ['text' => 'Проверяю', 'reply_broadcast' => false], ['edit'],
            ['send.channel' => 'channel', 'send.ts' => 'thread_ts']),
        'edit' => $node('edit', 'slack-update-message', ['blocks' => [$block]], [], ['reply.channel' => 'channel', 'reply.ts' => 'ts']),
    ], ['connection_id' => 'ignored'])
        ->assertJsonPath('status', 'success')->assertJsonPath('steps.2.output.thread_ts', $parent)->assertJsonPath('output.ts', $reply);

    Http::assertSentCount(4);
    [$dm, $message, $inThread, $edit] = Http::recorded()->map(fn ($pair) => $pair[0])->all();
    expect($dm->data())->toBe(['users' => 'U123'])
        ->and($message->hasHeader('Authorization', 'Bearer slack-test-token'))->toBeTrue()
        ->and($message->data())->toEqual(['channel' => 'D123', 'text' => 'Отчёт', 'blocks' => [
            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => 'Отчёт']],
            ['type' => 'image', 'image_url' => 'https://example.org/graph.png', 'alt_text' => 'График'],
        ]])
        ->and($inThread->data())->toEqual(['text' => 'Проверяю', 'channel' => 'D123', 'thread_ts' => $parent, 'reply_broadcast' => false])
        ->and($edit->data())->toEqual(['channel' => 'D123', 'ts' => $reply, 'blocks' => [$block]]);
});

test('a workflow shares binary image data in a thread with a separate unauthenticated transfer', function () {
    $url = 'https://files.slack.com/upload/v1/abc';
    $bytes = "\x89PNG\r\n\x1a\n\x00\xff";
    $parent = '1743000000.000010';
    Http::fake([
        SlackClient::ENDPOINT.'/files.getUploadURLExternal' => Http::response(['ok' => true, 'file_id' => 'F123', 'upload_url' => $url]),
        $url => Http::response('OK'),
        SlackClient::ENDPOINT.'/files.completeUploadExternal' => Http::response(['ok' => true, 'files' => [['id' => 'F123']]]),
    ]);
    ($this->runFlow)(['file' => ($this->node)('file', 'slack-upload-file', ['channel' => 'C123', 'filename' => 'graph.png'])], [
        'content_base64' => base64_encode($bytes), 'thread_ts' => $parent, 'alt_text' => 'График', 'initial_comment' => 'Отчёт',
    ])->assertJsonPath('status', 'success')->assertJsonPath('output', ['channel' => 'C123', 'file_id' => 'F123']);
    Http::assertSentCount(3);
    [$reserve, $upload, $complete] = Http::recorded()->map(fn ($pair) => $pair[0])->all();
    parse_str($reserve->body(), $form);
    expect($reserve->isForm())->toBeTrue()->and($reserve->hasHeader('Authorization', 'Bearer slack-test-token'))->toBeTrue()
        ->and($form)->toEqual(['filename' => 'graph.png', 'length' => (string) strlen($bytes), 'alt_txt' => 'График'])
        ->and($upload->url())->toBe($url)->and($upload->body())->toBe($bytes)->and($upload->hasHeader('Authorization'))->toBeFalse()
        ->and($complete->hasHeader('Authorization', 'Bearer slack-test-token'))->toBeTrue()
        ->and($complete->data())->toEqual(['files' => [['id' => 'F123', 'title' => 'graph.png']], 'channel_id' => 'C123',
            'thread_ts' => $parent, 'initial_comment' => 'Отчёт']);
});

test('a failed Slack upload stops before publishing the file', function () {
    $url = 'https://files.slack.com/upload/v1/abc';
    Http::fake([
        SlackClient::ENDPOINT.'/files.getUploadURLExternal' => Http::response(['ok' => true, 'file_id' => 'F123', 'upload_url' => $url]),
        $url => Http::response('unavailable', 503),
    ]);
    ($this->runFlow)(['file' => ($this->node)('file', 'slack-upload-file', ['channel' => 'C123', 'filename' => 'a.txt'])],
        ['content_base64' => base64_encode('abc')])->assertJsonPath('status', 'failed')->assertSee('503');
    Http::assertSentCount(2);
});

test('an edit can explicitly clear previous Block Kit content', function () {
    $target = ['channel' => 'C123', 'ts' => '1743000000.000010'];
    Http::fake([SlackClient::ENDPOINT.'/chat.update' => Http::response(['ok' => true] + $target)]);
    ($this->runFlow)(['edit' => ($this->node)('edit', 'slack-update-message', $target)], ['blocks' => []])
        ->assertJsonPath('status', 'success');
    expect(Http::recorded()->sole()[0]->data())->toEqual($target + ['blocks' => []]);
});

test('message actions use the Slack method and its timestamp parameter', function (string $type, string $method, string $tsField) {
    $ts = '1743000000.000010';
    $target = ['channel' => 'C123', 'ts' => $ts];
    $link = 'https://example.slack.com/archives/C123/p1743000000000010';
    Http::fake([SlackClient::ENDPOINT.'/'.$method.'*' => Http::response(['ok' => true, 'permalink' => $link] + $target)]);
    $result = ($this->runFlow)(['action' => ($this->node)('action', $type, $target + ['name' => 'eyes'])]);
    $result->assertJsonPath('status', 'success')->assertJsonPath('output.ts', $ts);
    $request = Http::recorded()->sole()[0];
    if ($method === 'chat.getPermalink') {
        $result->assertJsonPath('output.permalink', $link);
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $params);
        expect($request->method())->toBe('GET');
    } else {
        $params = $request->data();
        expect($request->method())->toBe('POST');
    }
    $expected = ['channel' => 'C123', $tsField => $ts];
    if (str_starts_with($method, 'reactions.')) {
        $expected['name'] = 'eyes';
    }
    expect($params)->toEqual($expected);
})->with([
    ['slack-delete-message', 'chat.delete', 'ts'],
    ['slack-add-reaction', 'reactions.add', 'timestamp'],
    ['slack-remove-reaction', 'reactions.remove', 'timestamp'],
    ['slack-get-permalink', 'chat.getPermalink', 'message_ts'],
]);

test('Slack reports rejected or unconfirmed sends without repeating the request', function (int $status, array $body, string $hint) {
    Http::fake([SlackClient::ENDPOINT.'/chat.postMessage' => Http::response($body, $status, ['Retry-After' => '15'])]);
    ($this->runFlow)(['send' => ($this->node)('send', 'slack-send-message', ['channel' => 'C123', 'text' => 'Привет'])])
        ->assertJsonPath('status', 'failed')->assertSee($hint)->assertDontSee('slack-test-token');
    Http::assertSentCount(1);
})->with([
    [200, ['ok' => false, 'error' => 'not_in_channel'], 'not_in_channel'],
    [429, [], '15'],
    [200, ['ok' => true, 'channel' => 'C123'], 'ts'],
]);

test('invalid Slack workflow payloads fail before contacting the API', function (string $type, array $input) {
    ($this->runFlow)(['action' => ($this->node)('action', $type, ['channel' => 'C123'])], $input)->assertJsonPath('status', 'failed');
    Http::assertNothingSent();
})->with([
    ['slack-send-message', []],
    ['slack-reply-in-thread', ['text' => 'нет родителя']],
    ['slack-update-message', ['text' => 'нет точного ts', 'ts' => 1743000000.00001]],
    ['slack-upload-file', ['content_base64' => '???', 'filename' => 'a.txt']],
]);
