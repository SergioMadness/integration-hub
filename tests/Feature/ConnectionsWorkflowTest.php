<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Mcp\McpTools;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

test('only access administrators can grant trusted owners use of private addresses', function () {
    $admin = User::factory()->create();
    $owner = User::factory()->create();
    $settings = ['kind' => 'http', 'endpoint' => 'https://127.0.0.1', 'name' => 'Orders', 'auth_mode' => 'none'];
    $this->actingAs($owner)->post(route('connections.store'), $settings)->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    $url = route('integration-access.update', $owner->uuid);
    config(['billing.admins' => [$owner->uuid], 'workflows.access_admins' => [$admin->uuid]]);
    $this->get(route('integration-access.index'))->assertForbidden();
    $this->patch($url, ['allowed' => 1])->assertForbidden();
    $this->actingAs($admin)->get(route('integration-access.index', ['email' => $owner->email]))->assertOk()->assertSee($owner->email);
    $this->patch($url, ['allowed' => 1])->assertSessionHasNoErrors();
    $this->actingAs($owner->fresh())->get(route('billing.index'))->assertSee('публичным и внутренним адресам');
    $node = ['id' => 'get', 'subsystem' => 'send-data', '_process_options' => ['connection_id' => $connection->id, 'method' => 'GET']];
    $this->post(route('flows.store'), ['name' => 'owned', 'is_active' => 1, 'flow_data' => json_encode(['get' => $node])])->assertSessionHasNoErrors();
    Http::preventStrayRequests();
    Http::fake(['https://127.0.0.1*' => Http::response(['ok' => true])]);
    $owned = Flow::sole();
    $this->postJson(route('flows.run', $owned), ['input' => []])->assertJsonPath('output.response.ok', true);
    $node['_process_options'] = ['url' => 'https://crm.example', 'method' => 'GET'];
    $this->post(route('flows.store'), ['name' => 'shared', 'is_active' => 1, 'flow_data' => json_encode(['get' => $node])])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::where('name', 'shared')->sole()), ['input' => []])->assertForbidden();
    $this->actingAs($admin)->patch($url, ['allowed' => 0])->assertSessionHasNoErrors();
    $this->actingAs($owner->fresh())->postJson(route('flows.run', $owned), ['input' => []])->assertForbidden();
    $nested = ['call' => ['id' => 'call', 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $owned->id]]];
    $this->post(route('flows.store'), ['name' => 'parent', 'is_active' => 1, 'flow_data' => json_encode($nested)])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::where('name', 'parent')->sole()), ['input' => []])->assertForbidden();
    Http::assertSentCount(1);
    $this->assertDatabaseCount('billing_usage', 1);
});

test('a new account can run its public HTTP connection and rotate its own credentials', function () {
    $this->post(route('register'), ['name' => 'Owner', 'email' => 'owner@example.org',
        'password' => 'secure-fixture', 'password_confirmation' => 'secure-fixture'])->assertRedirectToRoute('home');
    $settings = ['name' => 'Orders', 'endpoint' => 'https://1.1.1.1/api', 'kind' => 'http', 'auth_mode' => 'bearer'];
    $this->post(route('connections.store'), $settings + ['password' => 'initial-key'])->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    expect(DB::table('external_connections')->value('token'))->not->toContain('initial-key');
    $this->get(route('connections.edit', $connection))->assertOk()->assertDontSee('initial-key');
    $this->getJson(route('api.subsystems.index'))->assertOk()->assertDontSee('initial-key');
    $node = ['id' => 'get', 'subsystem' => 'send-data', '_process_options' => ['connection_id' => $connection->id, 'method' => 'GET', 'path' => 'orders']];
    $this->post(route('flows.store'), ['name' => 'order', 'is_active' => 1, 'flow_data' => json_encode([$node['id'] => $node])])->assertSessionHasNoErrors();
    Http::preventStrayRequests();
    Http::fake(['https://1.1.1.1/*' => Http::response(['ok' => true])]);
    $this->postJson(route('flows.preview'), ['nodes' => [$node['id'] => $node], 'input' => [], 'samples' => ['get' => ['mock' => 1]]])
        ->assertJsonPath('output.mock', 1);
    Http::assertNothingSent();
    $this->put(route('connections.update', $connection), $settings + ['password' => 'rotated-key'])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::sole()->id), ['input' => ['id' => 2]])->assertJsonPath('output.response.ok', true);
    Http::assertSent(fn (Request $r): bool => $r->url() === 'https://1.1.1.1/api/orders?id=2' && $r->hasHeader('Authorization', 'Bearer rotated-key'));

    $other = User::factory()->create();
    $this->actingAs($other)->get(route('connections.edit', $connection))->assertNotFound();
    $this->delete(route('connections.destroy', $connection))->assertNotFound();
    $this->postJson(route('flows.preview'), ['nodes' => [$node['id'] => $node], 'input' => []])->assertUnprocessable();
    $this->getJson(route('api.subsystems.index'))->assertDontSee($connection->id);
});

test('an ordinary owner can discover and run a tool on their public MCP connection', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post(route('connections.store'), ['kind' => 'mcp', 'name' => 'Public MCP',
        'endpoint' => 'https://1.1.1.1/mcp', 'auth_mode' => 'none'])->assertSessionHasNoErrors();
    $connection = ExternalConnection::sole();
    $tools = $this->mock(McpTools::class);
    $tools->shouldReceive('catalog')->once()->withArgs(fn (ExternalConnection $record): bool => $record->is($connection))
        ->andReturn([['name' => 'lookup']]);
    $tools->shouldReceive('call')->once()->withArgs(fn (ExternalConnection $record, string $name, array $arguments): bool => $record->is($connection) && $name === 'lookup' && $arguments === ['id' => 42])->andReturn(['found' => true]);
    $this->get(route('connections.edit', $connection))->assertOk();
    $this->postJson(route('api.connections.tools', $connection))->assertOk()->assertJsonPath('0.name', 'lookup');
    $node = ['id' => 'lookup', 'subsystem' => 'mcp-call-tool', '_process_options' => ['connection_id' => $connection->id, 'tool' => 'lookup']];
    $this->post(route('flows.store'), ['name' => 'MCP lookup', 'is_active' => 1, 'flow_data' => json_encode(['lookup' => $node])])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::sole()), ['input' => ['id' => 42]])->assertOk()->assertJsonPath('output.result.found', true);
    $this->actingAs(User::factory()->create())->postJson(route('api.connections.tools', $connection))->assertNotFound();
});

test('remote tool discovery, paginated schemas and an SSE tool result work through a saved flow', function () {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = new Process([PHP_BINARY, '-S', $address, base_path('tests/Fixtures/mcp-server.php')]);
    $server->start();
    try {
        $server->waitUntil(fn ($type, $line): bool => str_contains($line, 'started'));
        $owner = User::factory()->create();
        $this->actingAs($owner)->post(route('connections.store'), [
            'kind' => 'mcp', 'endpoint' => 'http://'.$address.'/mcp', 'name' => 'CRM', 'auth_mode' => 'bearer', 'password' => 'fixture-token',
        ])->assertSessionHasNoErrors();
        $connection = ExternalConnection::sole();
        $this->postJson(route('api.connections.tools', $connection))->assertForbidden();
        $owner->forceFill(['can_use_own_connections' => true])->save();
        $this->postJson(route('api.connections.tools', $connection))->assertOk()
            ->assertJsonPath('1.name', 'lookup')->assertJsonPath('1.inputSchema.properties.email.type', 'string');
        $node = ['id' => 'lookup', 'subsystem' => 'mcp-call-tool', '_process_options' => ['connection_id' => $connection->id, 'tool' => 'lookup'],
            '_mapping' => ['original.mail' => 'email']];
        $this->post(route('flows.store'), ['name' => 'lookup', 'is_active' => 1, 'flow_data' => json_encode([$node['id'] => $node])])->assertSessionHasNoErrors();
        $this->postJson(route('flows.run', Flow::sole()->id), ['input' => ['mail' => 'info@example.test']])
            ->assertOk()->assertJsonPath('output.result.email', 'info@example.test');
        $server->stop();
        $this->postJson(route('flows.preview'), ['input' => [], 'nodes' => [$node['id'] => $node], 'samples' => ['lookup' => ['result' => 42]]])
            ->assertJsonPath('output.result', 42);
    } finally {
        $server->stop();
    }
});
