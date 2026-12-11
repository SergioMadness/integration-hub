<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\GoogleDocs\GoogleDocsOperation;
use professionalweb\IntegrationHub\GoogleDocs\Services\GoogleApi;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['can_use_own_connections' => true]));
    $this->connectionSettings = ['name' => 'Договоры', 'kind' => 'google-docs', 'auth_mode' => 'bearer', 'password' => 'docs-test-token'];
    $this->post(route('connections.store'), $this->connectionSettings)->assertSessionHasNoErrors();
    $this->connection = ExternalConnection::sole();
    $this->stepOptions = ['connection_id' => $this->connection->id];
    $this->file = ['id' => 'doc_1', 'name' => 'Акт', 'mimeType' => GoogleApi::DOCUMENT_TYPE, 'parents' => ['old-folder']];
    $this->runBlock = function (string $operation, array $input = [], array $options = []) {
        $node = ['id' => 'step', 'subsystem' => 'google-docs-'.$operation, '_process_options' => $this->stepOptions + $options];
        $this->post(route('flows.store'), ['name' => 'Документы', 'is_active' => 1, 'flow_data' => json_encode(['step' => $node])])->assertSessionHasNoErrors();

        return $this->postJson(route('flows.run', Flow::sole()), ['input' => $input])->assertOk();
    };
});

test('Google Docs operations and personal connections are available in the editor', function () {
    $blocks = collect($this->getJson(route('api.subsystems.index'))->assertOk()->assertDontSee('docs-test-token')->json())
        ->where('module.name', 'Google Документы')->keyBy('id');
    $operations = array_column(GoogleDocsOperation::cases(), 'value');
    expect($blocks->keys()->all())->toBe($operations)
        ->and(json_decode(file_get_contents(base_path('scripts/deployment_catalog.json')), true)['google-docs']['operations'])->toBe($operations);
    foreach ($blocks as $block) {
        expect($block['options']['connection_id']['choices'])->toBe([$this->connection->id => 'Договоры'])
            ->and($block['available_fields'])->not->toHaveKey('connection_id');
    }
    $this->get(route('connections.edit', $this->connection))->assertOk()->assertSee('Google Документы')->assertDontSee('docs-test-token');
    $this->actingAs(User::factory()->create());
    $node = ['id' => 'r', 'subsystem' => 'google-docs-read', '_process_options' => $this->stepOptions];
    $this->postJson(route('flows.preview'), ['nodes' => ['r' => $node], 'input' => []])->assertUnprocessable();
    Http::assertNothingSent();
});

test('Google OAuth uses the selected Drive scope and Google servers for offline access', function () {
    $this->put(route('connections.update', $this->connection), [
        'auth_mode' => 'oauth2', 'client_id' => 'app-id', 'client_secret' => 'app-secret', 'google_scope' => 'drive',
        'endpoint' => 'https://example.org', 'token_url' => 'https://example.org', 'authorize_url' => 'https://example.org',
    ] + $this->connectionSettings)->assertSessionHasNoErrors();
    $this->get(route('connections.edit', $this->connection))->assertOk()->assertDontSee('app-secret');
    $url = $this->post(route('connections.oauth.authorize', $this->connection))->assertRedirect()->headers->get('Location');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    expect(parse_url($url, PHP_URL_HOST))->toBe('accounts.google.com')
        ->and($query)->toMatchArray(['access_type' => 'offline', 'prompt' => 'consent', 'scope' => 'https://www.googleapis.com/auth/drive']);
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-access', 'expires_in' => 3600, 'refresh_token' => 'google-refresh']),
        GoogleApi::DRIVE.'?*' => Http::response(['files' => []]),
    ]);
    $this->get($query['redirect_uri'].'?'.http_build_query(['state' => $query['state'], 'code' => 'code']))->assertSessionHasNoErrors();
    expect($this->connection->refresh()->endpoint)->toBe(GoogleApi::DOCS)
        ->and($this->connection->oauth_tokens['refresh_token'])->toBe('google-refresh');
    ($this->runBlock)('search')->assertJsonPath('status', 'success');
    Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer google-access'));
});

test('a workflow copies a template then replaces markers on the specified tab of the copy', function () {
    $nodes = [
        'copy' => ['id' => 'copy', 'subsystem' => 'google-docs-copy', 'next' => ['fill'], '_process_options' => $this->stepOptions + ['document_id' => 'template', 'title' => 'Акт']],
        'fill' => ['id' => 'fill', 'subsystem' => 'google-docs-fill-template', '_mapping' => ['copy.document_id' => 'document_id'],
            '_process_options' => $this->stepOptions + ['replacements' => '{"{{имя}}":"Анна","{{сумма}}":"0"}', 'tab_id' => 't.1']],
    ];
    $this->post(route('flows.store'), ['name' => 'Акт по шаблону', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    Http::fake([
        GoogleApi::DRIVE.'/template?*' => Http::response(['id' => 'template'] + $this->file),
        GoogleApi::DRIVE.'/template/copy?*' => Http::response($this->file),
        GoogleApi::DOCS.'/v1/documents/doc_1:batchUpdate' => Http::response(['documentId' => 'doc_1', 'replies' => [[], []]]),
    ]);
    $this->postJson(route('flows.run', Flow::sole()), ['input' => ['connection_id' => 'ignore']])->assertOk()
        ->assertJsonPath('status', 'success')->assertJsonPath('output.document_id', 'doc_1');
    $write = Http::recorded()[2][0];
    expect($write->hasHeader('Authorization', 'Bearer docs-test-token'))->toBeTrue()
        ->and(json_decode($write->body(), true)['requests'][1])->toBe(['replaceAllText' => [
            'containsText' => ['text' => '{{сумма}}', 'matchCase' => true], 'replaceText' => '0', 'tabsCriteria' => ['tabIds' => ['t.1']],
        ]]);
});

test('Google Docs reads nested tabs and table cells from a document URL', function () {
    $paragraph = fn (string $text): array => ['paragraph' => ['elements' => [['textRun' => ['content' => $text]]]]];
    $child = ['tabProperties' => ['tabId' => 't.1', 'title' => 'Приложение'], 'documentTab' => ['body' => ['content' => [$paragraph('Конец')]]]];
    $tabs = [['tabProperties' => ['tabId' => 't.0', 'title' => 'Акт'], 'childTabs' => [$child], 'documentTab' => ['body' => ['content' => [
        $paragraph("Акт\n"), ['table' => ['tableRows' => [['tableCells' => [['content' => [$paragraph('Ячейка')]]]]]]],
    ]]]]];
    Http::fake([GoogleApi::DOCS.'/v1/documents/doc_1?includeTabsContent=true' => Http::response(['documentId' => 'doc_1', 'title' => 'Акт', 'tabs' => $tabs])]);
    ($this->runBlock)('read', ['document_id' => 'https://docs.google.com/document/d/doc_1/edit'])
        ->assertJsonPath('output.text', "Акт\nЯчейка\nКонец")->assertJsonPath('output.tabs.1.tab_id', 't.1')
        ->assertJsonPath('output.document.tabs', $tabs);
});

test('document edits use a single guarded batch and preserve the Docs request structure', function (string $operation, array $input, string $expected) {
    Http::fake([GoogleApi::DOCS.'/v1/documents/doc_1:batchUpdate' => Http::response([
        'documentId' => 'doc_1', 'replies' => [[]], 'writeControl' => ['requiredRevisionId' => 'v2'],
    ])]);
    ($this->runBlock)($operation, $input, ['document_id' => 'doc_1', 'required_revision_id' => 'v1'])
        ->assertJsonPath('status', 'success')->assertJsonPath('output.revision_id', 'v2');
    $body = json_decode(Http::recorded()[0][0]->body());
    expect($body->writeControl->requiredRevisionId)->toBe('v1')
        ->and(json_encode($body->requests[0]))->toBe($expected);
    Http::assertSentCount(1);
})->with([
    ['append-text', ['text' => 'abc'], '{"insertText":{"text":"abc","endOfSegmentLocation":{}}}'],
    ['insert-text', ['text' => 'abc', 'index' => '3', 'tab_id' => 't.1'], '{"insertText":{"text":"abc","location":{"index":3,"tabId":"t.1"}}}'],
    ['replace-text', ['find' => 'X'], '{"replaceAllText":{"containsText":{"text":"X","matchCase":false},"replaceText":""}}'],
    ['delete-range', ['start_index' => 2, 'end_index' => 4], '{"deleteContentRange":{"range":{"startIndex":2,"endIndex":4}}}'],
    ['format-text', ['start_index' => 1, 'end_index' => 2, 'style' => ['bold' => true]], '{"updateTextStyle":{"range":{"startIndex":1,"endIndex":2},"textStyle":{"bold":true},"fields":"bold"}}'],
    ['format-paragraph', ['start_index' => 1, 'end_index' => 2, 'style' => '{"namedStyleType":"TITLE"}'], '{"updateParagraphStyle":{"range":{"startIndex":1,"endIndex":2},"paragraphStyle":{"namedStyleType":"TITLE"},"fields":"namedStyleType"}}'],
    ['insert-page-break', [], '{"insertPageBreak":{"endOfSegmentLocation":{}}}'],
    ['insert-image', ['image_url' => 'https://example.org/img.png'], '{"insertInlineImage":{"uri":"https:\/\/example.org\/img.png","endOfSegmentLocation":{}}}'],
    ['insert-table', ['rows' => 3, 'columns' => 4], '{"insertTable":{"rows":3,"columns":4,"endOfSegmentLocation":{}}}'],
    ['batch-update', ['requests' => '[{"insertPageBreak":{"endOfSegmentLocation":{}}}]'], '{"insertPageBreak":{"endOfSegmentLocation":{}}}'],
]);

test('Drive search escapes names, restricts the file type and passes pagination', function () {
    Http::fake([GoogleApi::DRIVE.'?*' => Http::response(['files' => [$this->file], 'nextPageToken' => 'next'])]);
    ($this->runBlock)('search', ['name_contains' => "O'Brien", 'folder_id' => 'folder', 'drive_id' => 'team', 'page_token' => 'prev'])
        ->assertJsonPath('output.files.0.id', 'doc_1')->assertJsonPath('output.next_page_token', 'next');
    parse_str(parse_url(Http::recorded()[0][0]->url(), PHP_URL_QUERY), $query);
    expect($query)->toMatchArray(['pageToken' => 'prev', 'driveId' => 'team', 'corpora' => 'drive'])
        ->and($query['q'])->toBe("mimeType = 'application/vnd.google-apps.document' and trashed = false and 'folder' in parents and name contains 'O\\'Brien'");
});

test('Google Drive uploads metadata and content together and keeps binary exports intact', function (string $operation) {
    $binary = "PK\0\xff";
    Http::fake([
        GoogleApi::DRIVE.'/doc_1?*' => Http::response($this->file),
        GoogleApi::DRIVE.'/doc_1/export?*' => Http::response($binary, 200, ['Content-Type' => 'application/pdf']),
        GoogleApi::UPLOAD.'?*' => Http::response($this->file),
    ]);
    if ($operation === 'export') {
        ($this->runBlock)('export', ['document_id' => 'doc_1'])->assertJsonPath('output.filename', 'Акт.pdf')
            ->assertJsonPath('output.content_base64', base64_encode($binary));
    } else {
        $content = $operation === 'import' ? ['content_base64' => base64_encode($binary), 'format' => 'docx'] : ['text' => 'Привет'];
        ($this->runBlock)($operation, $content + ['title' => 'Акт', 'folder_id' => 'folder_1'])->assertJsonPath('output.document_id', 'doc_1');
        $upload = Http::recorded()[0][0];
        expect($upload->header('Content-Type')[0])->toStartWith('multipart/related; boundary=')
            ->and($upload->body())->toContain('"parents":["folder_1"]', $operation === 'import' ? $binary : 'Привет');
        Http::assertSentCount(1);
    }
})->with(['create', 'import', 'export']);

test('invalid Google document input fails before contacting the API', function (string $operation, array $input) {
    ($this->runBlock)($operation, $input + ['document_id' => 'doc_1'])->assertJsonPath('status', 'failed');
    Http::assertNothingSent();
})->with([
    ['batch-update', ['requests' => '[broken']],
    ['delete-range', ['start_index' => 3, 'end_index' => 2]],
    ['insert-text', ['index' => 0, 'text' => 'X']],
    ['share', ['type' => 'user']],
    ['import', ['title' => 'File', 'content_base64' => '%%%']],
    ['read', ['document_id' => 'https://example.org/doc']],
]);

test('Drive refuses to trash another file type', function () {
    Http::fake([GoogleApi::DRIVE.'/doc_1?*' => Http::response(['mimeType' => 'application/vnd.google-apps.spreadsheet'] + $this->file)]);
    ($this->runBlock)('trash', ['document_id' => 'doc_1'])->assertJsonPath('status', 'failed');
    Http::assertSentCount(1);
});

test('replacing or clearing a tab protects its final newline and uses the version that supplied the indices', function (string $operation, array $args, bool $shouldWrite) {
    $doc = ['documentId' => 'doc_1', 'title' => 'Акт', 'revisionId' => 'v1', 'tabs' => [
        ['tabProperties' => ['tabId' => 't.first'], 'childTabs' => [
            ['tabProperties' => ['tabId' => 't.1'], 'documentTab' => ['body' => ['content' => [['endIndex' => 8]]]]],
        ]],
    ]];
    $replies = $operation === 'clear' ? [[]] : [[], []];
    Http::fake([
        GoogleApi::DOCS.'/v1/documents/doc_1?*' => Http::response($doc),
        GoogleApi::DOCS.'/v1/documents/doc_1:batchUpdate' => Http::response(['documentId' => 'doc_1', 'replies' => $replies]),
    ]);
    ($this->runBlock)($operation, $args + ['document_id' => 'doc_1', 'tab_id' => 't.1'])
        ->assertJsonPath('status', $shouldWrite ? 'success' : 'failed');
    Http::assertSentCount($shouldWrite ? 2 : 1);
    if ($shouldWrite) {
        $body = json_decode(Http::recorded()[1][0]->body(), true);
        expect($body['writeControl'])->toBe(['requiredRevisionId' => 'v1'])
            ->and($body['requests'][0])->toBe(['deleteContentRange' => ['range' => ['startIndex' => 1, 'endIndex' => 7, 'tabId' => 't.1']]]);
        if ($operation === 'overwrite') {
            expect($body['requests'][1]['insertText']['text'])->toBe("\n");
        }
    }
})->with([
    ['overwrite', ['text' => "\n"], true],
    ['clear', [], true],
    ['clear', ['required_revision_id' => 'outdated'], false],
    ['clear', ['tab_id' => 'missing'], false],
]);

test('Drive file operations use the selected document and Google method', function (string $operation, array $args, string $method, array $payload) {
    Http::fakeSequence()->push($this->file)->push($this->file);
    ($this->runBlock)($operation, $args + ['document_id' => 'doc_1'])->assertJsonPath('output.document_id', 'doc_1');
    $request = Http::recorded()[1][0];
    expect($request->method())->toBe($method)->and(parse_url($request->url(), PHP_URL_PATH))->toBe('/drive/v3/files/doc_1')
        ->and(json_decode($request->body(), true))->toBe($payload);
    if ($operation === 'move') {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        expect($query)->toMatchArray(['addParents' => 'folder', 'removeParents' => 'old-folder']);
    }
})->with([
    ['rename', ['title' => 'Копия'], 'PATCH', ['name' => 'Копия']],
    ['move', ['folder_id' => 'folder'], 'PATCH', []],
    ['trash', [], 'PATCH', ['trashed' => true]],
    ['restore', [], 'PATCH', ['trashed' => false]],
]);

test('Google Drive comments, permissions and revisions return mappable results', function (
    string $operation, array $args, string $method, string $path, array $payload, array $result, string $field, mixed $value,
) {
    Http::fakeSequence()->push($this->file)->push($result, $method === 'DELETE' ? 204 : 200);
    ($this->runBlock)($operation, $args + ['document_id' => 'doc_1'])->assertJsonPath('status', 'success')->assertJsonPath('output.'.$field, $value);
    $request = Http::recorded()[1][0];
    expect($request->method())->toBe($method)->and(parse_url($request->url(), PHP_URL_PATH))->toBe('/drive/v3/files/doc_1/'.$path)
        ->and(json_decode($request->body(), true) ?? [])->toBe($payload);
    parse_str(parse_url($request->url(), PHP_URL_QUERY) ?? '', $query);
    if ($method !== 'DELETE') {
        expect($query)->toHaveKey('fields');
    }
})->with([
    ['list-comments', [], 'GET', 'comments', [], ['comments' => [], 'nextPageToken' => 'more'], 'next_page_token', 'more'],
    ['add-comment', ['text' => 'Да'], 'POST', 'comments', ['content' => 'Да'], ['id' => 'c1'], 'comment_id', 'c1'],
    ['reply-comment', ['text' => 'Ок', 'comment_id' => 'c1'], 'POST', 'comments/c1/replies', ['content' => 'Ок'], ['id' => 'r1'], 'reply_id', 'r1'],
    ['resolve-comment', ['comment_id' => 'c1'], 'POST', 'comments/c1/replies', ['action' => 'resolve'], ['id' => 'r2'], 'comment_id', 'c1'],
    ['list-permissions', [], 'GET', 'permissions', [], ['permissions' => [['role' => 'reader']]], 'permissions.0.role', 'reader'],
    ['share', ['email' => 'user@example.org'], 'POST', 'permissions', ['type' => 'user', 'role' => 'reader', 'emailAddress' => 'user@example.org'], ['id' => 'p1'], 'permission_id', 'p1'],
    ['share', ['type' => 'anyone'], 'POST', 'permissions', ['type' => 'anyone', 'role' => 'reader', 'allowFileDiscovery' => false], ['id' => 'p2'], 'permission_id', 'p2'],
    ['update-permission', ['role' => 'writer', 'permission_id' => 'p1'], 'PATCH', 'permissions/p1', ['role' => 'writer'], ['id' => 'p1', 'role' => 'writer'], 'permission.role', 'writer'],
    ['revoke-permission', ['permission_id' => 'p1'], 'DELETE', 'permissions/p1', [], [], 'permission_id', 'p1'],
    ['list-revisions', [], 'GET', 'revisions', [], ['revisions' => [['id' => 'v1']]], 'revisions.0.id', 'v1'],
]);

test('a rejected write is surfaced without retrying or copying the provider response', function () {
    Http::fake([GoogleApi::DOCS.'/*' => Http::response(['error' => ['message' => 'sensitive-provider-data']], 403)]);
    ($this->runBlock)('append-text', ['document_id' => 'doc_1', 'text' => 'X'])->assertJsonPath('status', 'failed')
        ->assertDontSee('sensitive-provider-data')->assertDontSee('docs-test-token');
    Http::assertSentCount(1);
});
