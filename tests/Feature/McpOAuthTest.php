<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use professionalweb\IntegrationHub\Connections\ExternalConnection;

uses(RefreshDatabase::class);

function mcpOAuthClient(string $method = 'none'): array
{
    return test()->postJson(route('hub-mcp.register'), [
        'redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect'],
        'token_endpoint_auth_method' => $method, 'grant_types' => ['authorization_code', 'refresh_token'],
    ])->assertCreated()->json();
}

function mcpOAuthRequest(array $client, string $verifier): array
{
    return [
        'client_id' => $client['client_id'], 'redirect_uri' => $client['redirect_uris'][0], 'state' => 'my-state',
        'response_type' => 'code', 'scope' => 'workflows:read workflows:edit workflows:run offline_access',
        'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'code_challenge_method' => 'S256', 'resource' => route('hub-mcp'),
    ];
}

function mcpOAuthGrant(array $client, array $rights): array
{
    $verifier = Str::random(64);
    $params = mcpOAuthRequest($client, $verifier);
    $nonce = test()->get(route('hub-mcp.authorize', $params))->assertOk()->viewData('nonce');
    $redirect = test()->post(route('hub-mcp.decide'), ['nonce' => $nonce, 'decision' => 'approve'] + $rights)
        ->assertStatus(303)->headers->get('Location');
    parse_str(parse_url($redirect, PHP_URL_QUERY), $query);
    expect($redirect)->toStartWith($client['redirect_uris'][0].'?')
        ->and($query['state'])->toBe('my-state')->and($query['iss'])->toBe(rtrim(route('landing'), '/'));

    return ['grant_type' => 'authorization_code', 'client_id' => $params['client_id'], 'code_verifier' => $verifier,
        'code' => $query['code'], 'redirect_uri' => $params['redirect_uri'], 'resource' => $params['resource']];
}

function mcpExchange(array $params, array $headers = []): TestResponse
{
    return test()->post(route('hub-mcp.token'), $params, $headers + ['Content-Type' => 'application/x-www-form-urlencoded']);
}

function oauthTools(string $token): TestResponse
{
    return test()->postJson(route('hub-mcp'), ['jsonrpc' => '2.0', 'method' => 'tools/list', 'id' => 1],
        ['Authorization' => 'Bearer '.$token]);
}

test('MCP advertises the resource, OAuth endpoints and S256 for ChatGPT', function () {
    $challenge = $this->postJson(route('hub-mcp'), [])->assertUnauthorized()->headers->get('WWW-Authenticate');
    expect($challenge)->toContain('resource_metadata="'.route('hub-mcp.resource').'"');
    $issuer = rtrim(route('landing'), '/');
    foreach ([route('hub-mcp.resource'), $issuer.'/.well-known/oauth-protected-resource'] as $url) {
        $this->getJson($url)->assertOk()->assertJsonPath('resource', route('hub-mcp'))->assertJsonPath('authorization_servers.0', $issuer);
    }
    $this->getJson($issuer.'/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('issuer', $issuer)->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('authorization_endpoint', route('hub-mcp.authorize'))
        ->assertJsonPath('token_endpoint', route('hub-mcp.token'))->assertJsonPath('registration_endpoint', route('hub-mcp.register'));
    $this->postJson(route('hub-mcp.register'), ['redirect_uris' => ['https://chatgpt.com.example.org/connector_platform_oauth_redirect']])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_redirect_uri');
});

test('MCP binds OAuth consent and codes to the user, resource, client, callback and verifier', function () {
    $client = mcpOAuthClient();
    $params = mcpOAuthRequest($client, Str::random(64));
    $this->get(route('hub-mcp.authorize', $params))->assertRedirect(route('login'));
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $this->get(route('hub-mcp.authorize', ['redirect_uri' => 'https://untrusted.test'] + $params))->assertBadRequest();
    $this->get(route('hub-mcp.authorize', ['code_challenge_method' => 'plain'] + $params))->assertStatus(303);
    $nonce = $this->get(route('hub-mcp.authorize', $params))->assertOk()->viewData('nonce');
    $this->post(route('hub-mcp.decide'), ['nonce' => 'invalid', 'decision' => 'approve'])->assertBadRequest();
    $denied = $this->post(route('hub-mcp.decide'), ['nonce' => $nonce, 'decision' => 'deny'])->assertStatus(303);
    expect($denied->headers->get('Location'))->toContain('access_denied');
    $this->assertDatabaseCount('hub_mcp_oauth_grants', 0);
    $grant = mcpOAuthGrant($client, ['can_edit' => '1']);
    mcpExchange(['resource' => 'https://untrusted.test'] + $grant)->assertBadRequest()->assertJsonPath('error', 'invalid_target');
    mcpExchange(['client_id' => mcpOAuthClient()['client_id']] + $grant)->assertBadRequest();
    mcpExchange(['redirect_uri' => 'https://untrusted.test'] + $grant)->assertBadRequest();
    mcpExchange(['code_verifier' => Str::random(64)] + $grant)->assertBadRequest();
    $access = mcpExchange($grant)->assertOk()->assertJsonMissingPath('refresh_token')
        ->assertJsonPath('scope', 'workflows:read workflows:edit')->json('access_token');
    $tools = oauthTools($access)->assertOk()->json('result.tools');
    expect(array_column($tools, 'name'))->toContain('create_workflow')->not->toContain('publish_workflow', 'run_workflow');
    mcpExchange($grant)->assertBadRequest();
    oauthTools($access)->assertUnauthorized();
});

test('OAuth discovery preserves the public HTTPS origin across the site and panel', function () {
    $this->postJson('http://hub.test/oauth/mcp/register', [])->assertForbidden();
    $this->getJson('https://hub.test/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('issuer', 'https://hub.test')
        ->assertJsonPath('authorization_endpoint', 'https://cp.hub.test/oauth/mcp/authorize')
        ->assertJsonPath('registration_endpoint', 'https://hub.test/oauth/mcp/register');
    $this->getJson('https://hub.test/.well-known/oauth-protected-resource/api/mcp')
        ->assertJsonPath('resource', 'https://hub.test/api/mcp')
        ->assertJsonPath('authorization_servers.0', 'https://hub.test');
});

test('ChatGPT can refresh expiring tokens, and revoking a grant immediately stops access', function (string $method) {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $client = mcpOAuthClient($method);
    $grant = mcpOAuthGrant($client, ['can_run' => '1', 'can_edit' => '1', 'offline' => '1']);
    $auth = $method === 'client_secret_post' ? ['client_secret' => $client['client_secret']] : [];
    $headers = $method === 'client_secret_basic' ? ['Authorization' => 'Basic '.base64_encode($client['client_id'].':'.$client['client_secret'])] : [];
    if ($method !== 'none') {
        mcpExchange($grant)->assertUnauthorized();
    }
    $tokens = mcpExchange($grant + $auth, $headers)->assertOk()->json();
    $row = DB::table('hub_mcp_oauth_grants')->sole();
    expect($row->access_hash)->toBe(hash('sha256', $tokens['access_token']))
        ->and($row->refresh_hash)->toBe(hash('sha256', $tokens['refresh_token']));
    $this->get(route('mcp-tokens.index'))->assertOk()->assertSee('ChatGPT · OAuth')->assertDontSee($tokens['access_token']);
    $this->travel(61)->minutes();
    oauthTools($tokens['access_token'])->assertUnauthorized();
    $refresh = ['grant_type' => 'refresh_token', 'client_id' => $client['client_id'], 'refresh_token' => $tokens['refresh_token']] + $auth;
    $updated = mcpExchange($refresh, $headers)->assertOk()->json();
    expect($updated['refresh_token'])->not->toBe($tokens['refresh_token']);
    oauthTools($updated['access_token'])->assertOk();
    if ($method === 'none') {
        mcpExchange($refresh)->assertBadRequest();
    } else {
        $this->actingAs(User::factory()->create())->delete(route('mcp-tokens.destroy', $row->id))->assertNotFound();
        $this->actingAs($owner)->delete(route('mcp-tokens.destroy', $row->id))->assertRedirect();
    }
    oauthTools($updated['access_token'])->assertUnauthorized();
    mcpExchange(['refresh_token' => $updated['refresh_token']] + $refresh, $headers)->assertBadRequest();
})->with(['none', 'client_secret_post', 'client_secret_basic']);

test('an OAuth client builds, tests, revises and runs a connected workflow without receiving credentials', function () {
    Http::preventStrayRequests();
    Http::fake(['https://orders.example.test/orders*' => Http::response(['id' => 'real-result'])]);
    $owner = User::factory()->create(['can_use_own_connections' => true]);
    $connection = new ExternalConnection(['name' => 'Orders', 'kind' => 'http', 'endpoint' => 'https://orders.example.test', 'token' => 'private-credential']);
    $connection->owner_id = $owner->uuid;
    $connection->save();
    $this->actingAs($owner);
    $access = mcpExchange(mcpOAuthGrant(mcpOAuthClient(), ['can_run' => '1', 'can_edit' => '1']))->assertOk()->json('access_token');
    auth()->logout();
    $call = function (string $name, array $args = []) use ($access): array {
        return $this->postJson(route('hub-mcp'), [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => $name, 'arguments' => (object) $args],
        ], ['Authorization' => 'Bearer '.$access, 'Origin' => 'https://chatgpt.com'])->assertOk()->assertDontSee('private-credential')
            ->assertJsonPath('result.isError', false)->json('result.structuredContent');
    };
    $example = $call('get_workflow_examples')['examples'][1];
    $nodes = $example['nodes'];
    $nodes['lookup']['_process_options']['connection_id'] = $call('list_connections', ['kind' => 'http'])['connections'][0]['id'];
    expect($call('validate_workflow', ['nodes' => $nodes])['valid'])->toBeTrue();
    $draft = $call('create_workflow', ['name' => 'Orders', 'nodes' => $nodes]);
    $flow = ['flow_id' => $draft['flow_id']];
    expect($draft['editor_url'])->toBe(route('flows.edit', $flow['flow_id']));
    $nodes['ok']['_process_options']['sources'] = ['order_id' => 'response.id'];
    $updated = $call('update_workflow', $flow + ['nodes' => $nodes, 'editor_revision' => $draft['editor_revision']]);
    $test = $call('preview_workflow', $flow + ['input' => $example['input'], 'samples' => ['lookup' => ['response' => ['id' => 'preview']]]]);
    expect($test['output'])->toBe(['order_id' => 'preview']);
    Http::assertNothingSent();
    $call('publish_workflow', $flow + ['is_active' => true, 'editor_revision' => $updated['editor_revision']]);
    $result = $call('run_workflow', $flow + ['input' => $example['input'], 'idempotency_key' => 'order-42']);
    expect($result['output'])->toBe(['order_id' => 'real-result'])
        ->and($call('get_run_details', ['run_id' => $result['run_id']])['steps'][1]['id'])->toBe('ok');
    Http::assertSentCount(1);
});
