<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\YandexMetrika\Services\MetrikaClient;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->actingAs(User::factory()->create(['can_use_own_connections' => true]));
    $this->settings = ['name' => 'Аналитика', 'kind' => 'yandex-metrika', 'auth_mode' => 'bearer', 'password' => 'metrika-test-token'];
    $this->post(route('connections.store'), $this->settings)->assertSessionHasNoErrors();
    $this->connection = ExternalConnection::sole();
    $this->stepOptions = ['connection_id' => $this->connection->id, 'counter_id' => 42];
    $this->publish = function (array $nodes): Flow {
        $this->post(route('flows.store'), ['name' => 'Метрика', 'is_active' => 1, 'flow_data' => json_encode($nodes)])
            ->assertSessionHasNoErrors();

        return Flow::sole();
    };
});

test('the editor lists the three Metrika operations and runs a paged report', function () {
    $blocks = collect($this->getJson(route('api.subsystems.index'))->assertOk()->assertDontSee('metrika-test-token')->json())
        ->where('module.name', 'Яндекс.Метрика')->keyBy('id');
    expect($blocks->keys()->all())->toBe(['yandex-metrika-report', 'yandex-metrika-upload-conversions', 'yandex-metrika-upload-status']);
    foreach ($blocks as $block) {
        expect($block['options']['connection_id']['choices'])->toBe([$this->connection->id => 'Аналитика']);
    }
    $options = $this->stepOptions + ['metrics' => 'ym:s:visits', 'dimensions' => 'ym:s:date', 'date1' => '6daysAgo', 'limit' => 1];
    $flow = ($this->publish)(['report' => ['id' => 'report', 'subsystem' => 'yandex-metrika-report', '_process_options' => $options]]);
    $report = ['data' => [['dimensions' => [['name' => '2026-01-05']], 'metrics' => [12]]], 'totals' => [81], 'total_rows' => 7, 'sampled' => false];
    Http::fake([MetrikaClient::ENDPOINT.'/stat/v1/data?*' => Http::response($report)]);
    $this->postJson(route('flows.run', $flow), ['input' => ['offset' => 2, 'metrics' => 'ym:s:users', 'connection_id' => 'ignored']])
        ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('output', $report);
    Http::assertSent(function (Request $request): bool {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        expect($query)->toEqual(['ids' => '42', 'metrics' => 'ym:s:users', 'dimensions' => 'ym:s:date', 'date1' => '6daysAgo', 'limit' => '1', 'offset' => '2']);

        return $request->method() === 'GET' && $request->hasHeader('Authorization', 'OAuth metrika-test-token');
    });
});

test('a saved flow uploads escaped CSV and passes the returned ID to the status step', function () {
    $flow = ($this->publish)([
        'send' => ['id' => 'send', 'subsystem' => 'yandex-metrika-upload-conversions', 'next' => ['check'],
            '_process_options' => $this->stepOptions + ['target' => 'payment']],
        'check' => ['id' => 'check', 'subsystem' => 'yandex-metrika-upload-status', '_process_options' => $this->stepOptions,
            '_mapping' => ['send.upload_id' => 'upload_id']],
    ]);
    $url = MetrikaClient::ENDPOINT.'/management/v1/counter/42/offline_conversions';
    Http::fake([
        $url.'/upload' => Http::response(['uploading' => ['id' => 24, 'status' => 'UPLOADED']]),
        $url.'/uploading/24' => Http::response(['uploading' => ['id' => 24, 'status' => 'PROCESSED', 'line_quantity' => 2]]),
    ]);
    $this->postJson(route('flows.run', $flow), ['input' => ['conversions' => [
        ['user_id' => 'ООО "Мир", филиал', 'date_time' => 1700000000, 'price' => 0, 'currency' => 'RUB'],
        ['client_id' => '000123', 'target' => 'lead', 'date_time' => 1700000010],
    ]]])->assertOk()->assertJsonPath('steps.0.output.status', 'UPLOADED')->assertJsonPath('output.status', 'PROCESSED')
        ->assertJsonPath('output.line_quantity', 2);
    Http::assertSentCount(2);
    $upload = Http::recorded()[0][0];
    expect($upload->method())->toBe('POST')->and($upload->hasHeader('Authorization', 'OAuth metrika-test-token'))->toBeTrue()
        ->and($upload->body())->toContain('name="file"', 'filename="conversions.csv"', 'ClientId,UserId,Yclid,PurchaseId,Target,DateTime,Price,Currency',
            ',"ООО ""Мир"", филиал",,,payment,1700000000,0,RUB', '000123,,,,lead,1700000010');
});

test('invalid Metrika conversions stop before any rows are uploaded', function (array $input) {
    $flow = ($this->publish)(['send' => ['id' => 'send', 'subsystem' => 'yandex-metrika-upload-conversions',
        '_process_options' => $this->stepOptions + ['target' => 'payment']]]);
    $this->postJson(route('flows.run', $flow), ['input' => $input])->assertOk()->assertJsonPath('status', 'failed');
    Http::assertNothingSent();
})->with([
    'missing visitor' => [['date_time' => 1700000000]],
    'future timestamp' => [['client_id' => '12345', 'date_time' => 7258118400]],
    'partial batch' => [['conversions' => [['client_id' => 12, 'date_time' => 1700000000], 'broken']]],
]);

test('Metrika reports an unconfirmed upload without retrying or exposing the provider response', function (int $status, array $body) {
    $flow = ($this->publish)(['send' => ['id' => 'send', 'subsystem' => 'yandex-metrika-upload-conversions', '_process_options' => $this->stepOptions]]);
    Http::fake([MetrikaClient::ENDPOINT.'/*' => Http::response($body, $status)]);
    $this->postJson(route('flows.run', $flow), ['input' => ['yclid' => '12345', 'date_time' => 1700000000, 'target' => 'lead']])
        ->assertOk()->assertJsonPath('status', 'failed')->assertDontSee('private-response-text');
    Http::assertSentCount(1);
})->with([[200, ['uploading' => ['status' => 'UPLOADED']]], [403, ['message' => 'private-response-text']], [429, []]]);

test('Metrika connections use the official endpoint and are scoped to type and owner', function () {
    $this->post(route('connections.update', $this->connection), ['_method' => 'PUT', 'endpoint' => 'https://example.org'] + $this->settings)
        ->assertSessionHasNoErrors();
    expect($this->connection->refresh()->endpoint)->toBe(MetrikaClient::ENDPOINT);
    $this->post(route('connections.store'), ['password' => null] + $this->settings)->assertSessionHasErrors('password');
    $this->post(route('connections.store'), ['auth_mode' => 'none'] + $this->settings)->assertSessionHasErrors('auth_mode');
    $this->post(route('connections.store'), ['kind' => 'http', 'endpoint' => 'https://example.org'] + $this->settings)->assertSessionHasNoErrors();
    $node = ['id' => 'report', 'subsystem' => 'yandex-metrika-report', '_process_options' => ['connection_id' => ExternalConnection::where('kind', 'http')->sole()->id]];
    $this->postJson(route('flows.preview'), ['nodes' => ['report' => $node], 'input' => []])->assertUnprocessable();
    $this->actingAs(User::factory()->create());
    $node['_process_options'] = $this->stepOptions;
    $this->postJson(route('flows.preview'), ['nodes' => ['report' => $node], 'input' => []])->assertUnprocessable();
    $this->getJson(route('api.subsystems.index'))->assertOk()->assertDontSee($this->connection->id);
    Http::assertNothingSent();
});
