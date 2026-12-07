<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
    config(['workflows.integration_operators' => [$this->owner->uuid]]);
    $this->settings = [
        'name' => 'Orders', 'kind' => 'http', 'endpoint' => 'https://orders.example/api',
        'auth_mode' => 'oauth2', 'authorize_url' => 'https://login.example/authorize?access_type=offline',
        'token_url' => 'https://login.example/token', 'client_id' => 'orders-id',
        'client_auth' => 'client_secret_basic', 'client_secret' => 'orders-secret', 'scope' => 'orders.read',
    ];
});

function beginConnectionOAuth(ExternalConnection $connection): array
{
    $url = test()->post(route('connections.oauth.authorize', $connection))->assertRedirect()->headers->get('Location');
    parse_str(parse_url($url, PHP_URL_QUERY), $query);

    return $query;
}

test('an HTTP workflow uses its OAuth grant and refreshes rotating tokens only once per expiry', function () {
    config(['workflows.integration_operators' => []]);
    $this->settings = [...$this->settings, 'endpoint' => 'https://1.1.1.1/api',
        'authorize_url' => 'https://1.1.1.1/authorize?access_type=offline', 'token_url' => 'https://1.1.1.1/token'];
    $this->post(route('connections.store'), $this->settings)->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    $this->get(route('connections.edit', $connection))->assertOk()
        ->assertSee(route('connections.oauth.callback', $connection))->assertSee('Авторизовать подключение')->assertDontSee('orders-secret');
    $query = beginConnectionOAuth($connection);
    expect($query)->toMatchArray([
        'response_type' => 'code', 'client_id' => 'orders-id', 'scope' => 'orders.read', 'access_type' => 'offline',
        'redirect_uri' => route('connections.oauth.callback', $connection), 'code_challenge_method' => 'S256',
    ])->not->toHaveKey('client_secret');

    Http::fake([
        $this->settings['token_url'] => Http::sequence()
            ->push(['access_token' => 'first-access', 'refresh_token' => 'first-refresh', 'expires_in' => 60, 'token_type' => 'bearer'])
            ->push(['access_token' => 'second-access', 'refresh_token' => 'rotated-refresh', 'expires_in' => 60])
            ->push(['access_token' => 'third-access', 'expires_in' => 60]),
        'https://1.1.1.1/api/*' => Http::response(['count' => 5]),
    ]);
    $callback = $query['redirect_uri'].'?'.http_build_query(['code' => 'one-time-code', 'state' => $query['state']]);
    $this->get($callback)->assertRedirect(route('connections.edit', $connection))->assertSessionHasNoErrors();
    $this->get($callback)->assertSessionHasErrors('oauth');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === $this->settings['token_url']
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('orders-id:orders-secret'))
        && $request['grant_type'] === 'authorization_code' && $request['code'] === 'one-time-code'
        && $request['redirect_uri'] === $query['redirect_uri']
        && rtrim(strtr(base64_encode(hash('sha256', $request['code_verifier'], true)), '+/', '-_'), '=') === $query['code_challenge']);
    $raw = DB::table('external_connections')->first();
    expect($raw->oauth_settings)->not->toContain('orders-secret')
        ->and($raw->oauth_tokens)->not->toContain('first-access', 'first-refresh')
        ->and($connection->fresh()->toArray())->not->toHaveKeys(['oauth_tokens', 'oauth_settings']);

    $node = ['id' => 'get', 'subsystem' => 'send-data', '_process_options' => ['connection_id' => $connection->id, 'method' => 'GET', 'path' => 'orders']];
    $this->post(route('flows.store'), ['name' => 'Orders', 'is_active' => 1, 'flow_data' => json_encode(['get' => $node])])->assertSessionHasNoErrors();
    $run = route('flows.run', Flow::sole());
    $this->postJson($run, ['input' => []])->assertJsonPath('output.response.count', 5);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://1.1.1.1/api/orders' && $request->hasHeader('Authorization', 'Bearer first-access'));
    $this->travel(61)->seconds();
    $expired = $connection->fresh();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.response.count', 5);
    expect($expired->authHeaders())->toBe(['Authorization' => 'Bearer second-access']);
    Http::assertSentCount(4);
    $this->travel(61)->seconds();
    expect($connection->fresh()->authHeaders())->toBe(['Authorization' => 'Bearer third-access'])
        ->and($connection->fresh()->oauth_tokens['refresh_token'])->toBe('rotated-refresh');
    Http::assertSent(fn (Request $request): bool => $request->url() === $this->settings['token_url']
        && $request['grant_type'] === 'refresh_token' && $request['refresh_token'] === 'rotated-refresh');
});

test('an OAuth callback requires current network access, owner, configuration and unexpired session state', function () {
    Http::fake();
    $this->settings = [...$this->settings, 'endpoint' => 'https://1.1.1.1/api', 'authorize_url' => 'https://1.1.1.1/authorize', 'token_url' => 'https://127.0.0.1/token'];
    $this->post(route('connections.store'), $this->settings)->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    $url = route('connections.oauth.callback', $connection);
    $query = beginConnectionOAuth($connection);
    $callback = $url.'?code=code&state='.$query['state'];

    $this->get($url.'?code=code&state=wrong')->assertSessionHasErrors('oauth');
    config(['workflows.integration_operators' => []]);
    $this->get($callback)->assertForbidden();
    $other = User::factory()->create();
    $this->actingAs($other)->post(route('connections.oauth.authorize', $connection))->assertNotFound();
    config(['workflows.integration_operators' => [$this->owner->uuid, $other->uuid]]);
    $this->post(route('connections.oauth.authorize', $connection))->assertNotFound();
    $this->get($callback)->assertSessionHasErrors('oauth');
    $this->actingAs($this->owner);
    $this->put(route('connections.update', $connection), [...$this->settings, 'scope' => 'orders.write'])->assertSessionHasNoErrors();
    $this->get($callback)->assertSessionHasErrors('oauth');
    $query = beginConnectionOAuth($connection);
    $this->travel(11)->minutes();
    $this->get($url.'?code=code&state='.$query['state'])->assertSessionHasErrors('oauth');
    $query = beginConnectionOAuth($connection);
    $this->get($url.'?error=access_denied&state='.$query['state'])->assertSessionHasErrors('oauth');
    $this->get($url.'?code=code&state='.$query['state'])->assertSessionHasErrors('oauth');
    expect(fn () => $connection->fresh()->authHeaders())->toThrow(DomainException::class);
    Http::assertNothingSent();
});

test('changing OAuth settings invalidates tokens and cannot forward a stored secret to another server', function () {
    $this->post(route('connections.store'), $this->settings)->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    $url = route('connections.update', $connection);
    $connection->oauth_tokens = ['access_token' => 'access', 'refresh_token' => null, 'expires_at' => null];
    $connection->save();
    $settings = $this->settings;
    unset($settings['client_secret']);
    $this->put($url, [...$settings, 'name' => 'New name'])->assertSessionHasNoErrors();
    expect($connection->fresh()->authHeaders())->toBe(['Authorization' => 'Bearer access']);
    $this->put($url, [...$settings, 'token_url' => 'https://other.example/token'])->assertSessionHasErrors('client_secret');
    $this->put($url, [...$this->settings, 'token_url' => 'http://other.example/token'])->assertSessionHasErrors('token_url');
    expect(session()->getOldInput())->not->toHaveKey('client_secret');
    $this->put($url, [...$settings, 'endpoint' => 'https://other.example/api'])->assertSessionHasNoErrors();
    expect($connection->fresh()->oauth_tokens)->toBeNull();
    $this->put($url, [...$settings, 'auth_mode' => 'bearer'])->assertSessionHasErrors('password');
    $this->put($url, [...$settings, 'auth_mode' => 'bearer', 'password' => 'static-key'])->assertSessionHasNoErrors();
    expect($connection->fresh()->authHeaders())->toBe(['Authorization' => 'Bearer static-key'])
        ->and($connection->fresh()->oauth_settings)->toBeNull();
});

test('MCP OAuth requests bind the grant to its resource and support registered client authentication methods', function (string $method) {
    $settings = [...$this->settings, 'kind' => 'mcp', 'client_auth' => $method, 'endpoint' => 'https://mcp.example/tools'];
    $this->post(route('connections.store'), [...$settings, 'client_id' => null, 'client_secret' => null])->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    $this->post(route('connections.oauth.authorize', $connection))->assertSessionHasErrors('client_id');
    $this->put(route('connections.update', $connection), $settings)->assertSessionHasNoErrors();
    $query = beginConnectionOAuth($connection);
    expect($query['resource'])->toBe($settings['endpoint']);
    Http::fake([$settings['token_url'] => Http::sequence()
        ->push(['access_token' => 'mcp-access', 'expires_in' => 30, 'refresh_token' => 'refresh'])
        ->push(['error' => 'invalid_grant'], 400)]);
    $this->get($query['redirect_uri'].'?code=code&state='.$query['state'])->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request): bool => $request['resource'] === $settings['endpoint']
        && $request['client_id'] === 'orders-id' && ! $request->hasHeader('Authorization')
        && ($request->data()['client_secret'] ?? null) === ($method === 'none' ? null : 'orders-secret'));
    expect($connection->fresh()->authHeaders())->toBe(['Authorization' => 'Bearer mcp-access']);
    $this->travel(31)->seconds();
    $this->postJson(route('api.connections.tools', $connection))->assertStatus(502)->assertDontSee('mcp-access');
    expect($connection->fresh()->hasOAuthGrant())->toBeFalse();
})->with(['none', 'client_secret_post']);

test('an unsuccessful OAuth exchange hides provider details and preserves a working grant', function (int $status, array $response) {
    $this->post(route('connections.store'), $this->settings)->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    $connection->oauth_tokens = ['access_token' => 'working', 'refresh_token' => null, 'expires_at' => null];
    $connection->save();
    Http::fake([$this->settings['token_url'] => Http::response($response, $status, ['Location' => 'https://elsewhere.example/token'])]);
    $query = beginConnectionOAuth($connection);
    $callback = $query['redirect_uri'].'?code=code&state='.$query['state'];
    $this->get($callback)->assertSessionHasErrors('oauth');
    $this->get(route('connections.edit', $connection))->assertOk()->assertDontSee('sensitive-details');
    expect($connection->fresh()->authHeaders())->toBe(['Authorization' => 'Bearer working']);
    $this->get($callback)->assertSessionHasErrors('oauth');
    Http::assertSentCount(1);
})->with([
    'redirect' => [307, []],
    'provider error' => [400, ['error' => 'invalid_client', 'error_description' => 'sensitive-details']],
    'invalid token' => [200, ['access_token' => "token\r\nsensitive-details"]],
]);
