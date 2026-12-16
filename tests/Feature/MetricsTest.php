<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\Metrics\Recorder;
use professionalweb\IntegrationHub\Metrics\Rollups;

uses(RefreshDatabase::class);

function metricsAdmin(): User
{
    $admin = User::factory()->create();
    config(['metrics.admins' => [$admin->uuid]]);
    test()->actingAs($admin);

    return $admin;
}

function metricsFlow(User $owner, array $nodes): Flow
{
    test()->actingAs($owner)->post(route('flows.store'), [
        'name' => 'Orders', 'is_active' => 1, 'flow_data' => json_encode($nodes),
    ])->assertSessionHasNoErrors();

    return Flow::where('owner_id', $owner->uuid)->sole();
}

test('only administrators have a system dashboard and the data stays out of analytics', function () {
    $url = route('metrics.index');
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get($url)->assertForbidden();
    $this->get(route('home'))->assertDontSee($url);
    metricsAdmin();
    config(['services.yandex_metrika.id' => '12345']);
    $this->get(route('home'))->assertSee($url);
    $this->get($url)->assertOk()->assertSee('Мониторинг')->assertDontSee('mc.yandex.ru')->assertHeader('Cache-Control', 'no-store, private');
    $this->getJson(route('metrics.index', ['period' => 'custom', 'from' => '2026-01-05', 'to' => '2026-01-01']))->assertUnprocessable();
    $this->getJson(route('metrics.index', ['flow_id' => 'invalid']))->assertUnprocessable();
});

test('external calls, replays, refusals, manual launches and failed operations remain distinct', function () {
    $admin = metricsAdmin();
    $owner = User::factory()->create();
    config(['workflows.integration_operators' => [$owner->uuid]]);
    $nodes = [
        'begin' => ['id' => 'begin', 'subsystem' => 'start', 'next' => ['send']],
        'send' => ['id' => 'send', 'subsystem' => 'send-data', '_process_options' => ['url' => 'https://orders.test/accept', 'method' => 'POST']],
    ];
    $flow = metricsFlow($owner, $nodes);
    $token = $this->postJson(route('flows.webhook-token', $flow->id))->json('token');
    $headers = ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => 'delivery-42'];
    $hook = route('flows.webhook', $flow->id);
    $body = ['password' => 'private-content'];
    Http::fake(['orders.test/*' => Http::response(['secret' => 'private-response'], 429)]);
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => $body, 'samples' => ['send' => []]])->assertOk();
    $this->postJson($hook, $body, $headers)->assertUnprocessable();
    $this->postJson($hook, $body, $headers)->assertUnprocessable();
    $this->postJson($hook, $body)->assertUnauthorized();
    $this->postJson(route('flows.run', $flow->id), ['input' => $body])->assertOk();
    Http::assertSentCount(2);

    $this->actingAs($admin);
    $response = $this->get(route('metrics.index'))->assertOk();
    expect($response->viewData('current'))->toMatchArray(['call' => 3, 'duplicate' => 1, 'accepted' => 1,
        'rejected' => 1, 'process' => 2, 'external' => 1, 'done' => 2, 'failed' => 2, 'errors' => 2, 'api' => 2]);
    $this->assertDatabaseHas('metric_events', ['kind' => 'module', 'operation' => 'send-data',
        'owner_id' => $owner->uuid, 'flow_id' => $flow->id, 'error_code' => 'http_429']);
    expect(json_encode(DB::table('metric_events')->get()))->not->toContain('private-content', 'private-response', $token);
    $this->artisan('metrics:aggregate')->assertSuccessful();
    foreach (['modules', 'clients', 'flows', 'history', 'services', 'errors'] as $tab) {
        $page = $this->get(route('metrics.index', ['tab' => $tab, 'owner_id' => $owner->uuid, 'module' => 'send-data', 'period' => '7d']))
            ->assertOk()->assertDontSee('private-content')->assertDontSee('private-response');
        expect($page->viewData('current'))->toMatchArray(['process' => 2, 'call' => 2, 'errors' => 2, 'api' => 2]);
    }
    $this->get(route('metrics.index', ['tab' => 'history', 'operation' => 'send-data']))->assertSee('http_429');
    $this->get(route('metrics.index', ['source' => 'manual']), ['X-Requested-With' => 'XMLHttpRequest'])
        ->assertOk()->assertViewIs('metrics-summary')->assertViewHas('current', fn ($data) => $data['process'] === 1 && ! $data['call']);
    $this->get(route('metrics.index', ['owner_id' => $admin->uuid]))->assertViewHas('current', fn ($data) => ! $data['done']);
});

test('late completions, previous workflow history and pruning preserve weighted aggregates', function () {
    $this->travelTo(Carbon::parse('2026-12-01 12:20:00'));
    $owner = metricsAdmin();
    $flow = metricsFlow($owner, ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    DB::table('workflow_runs')->insert(['id' => Str::uuid(), 'flow_id' => $flow->id, 'source' => 'webhook',
        'status' => 'success', 'created_at' => now()->subSeconds(3), 'updated_at' => now(), 'steps' => '[]']);
    $rollups = app(Rollups::class);
    foreach (range(1, 20) as $i) {
        Recorder::enqueue("job-$i", 'telegram-send', 'sender', ['source' => 'events', 'owner_id' => $owner->uuid,
            'flow_id' => $flow->id, 'attempt' => $i === 20 ? 2 : 1]);
        if ($i < 20) {
            Recorder::finish("job-$i", null, ['duration_ms' => 10]);
        }
    }
    expect($rollups->aggregate())->toBe(20)->and($rollups->aggregate())->toBe(0);
    $this->travel(1)->hour();
    Recorder::finish('job-20', null, ['duration_ms' => 2000]);
    $url = route('metrics.index', ['period' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-01']);
    $this->get($url)->assertOk()->assertViewHas('current', fn ($data) => $data['done'] === 20 && $data['process_ms'] === 3000);
    expect($rollups->aggregate())->toBe(1)->and($rollups->aggregate())->toBe(0);
    $this->travel(100)->days();
    $this->artisan('metrics:prune')->assertSuccessful();
    $this->assertDatabaseCount('metric_events', 0);
    $this->assertDatabaseCount('workflow_runs', 1);
    $this->assertDatabaseMissing('metric_rollups', ['grain' => 'hour']);
    $stats = $this->get($url)->assertOk()->viewData('groups')['modules']['messenger'];
    expect($stats)->toMatchArray(['done' => 20, 'duration' => 2190, 'p95' => 10, 'retries' => 1]);
});

test('the rolling 24-hour view splits the first hour after aggregation', function () {
    metricsAdmin();
    $this->travelTo(Carbon::parse('2026-12-01 13:00:00'));
    Recorder::call('webhook', 'rejected');
    $this->travel(31)->minutes();
    Recorder::call('webhook', 'rejected');
    $this->travelTo(Carbon::parse('2026-12-02 13:30:00'));
    Recorder::call('webhook', 'rejected');
    app(Rollups::class)->aggregate();
    $page = $this->get(route('metrics.index'))->assertOk();
    expect($page->viewData('current')['call'])->toBe(2)->and($page->viewData('previous')['call'])->toBe(1);
});

test('a recovered operation remains a module error without failing the process', function () {
    $owner = metricsAdmin();
    config(['workflows.integration_operators' => [$owner->uuid]]);
    $flow = metricsFlow($owner, [
        'send' => ['id' => 'send', 'subsystem' => 'send-data', 'next' => ['ok', 'handled'],
            '_process_options' => ['method' => 'GET', 'url' => 'https://example.test/lookup'],
            'condition' => [['operation' => 'on-error', 'result' => ['handled']]]],
        'ok' => ['id' => 'ok', 'subsystem' => 'condition'],
        'handled' => ['id' => 'handled', 'subsystem' => 'condition'],
    ]);
    Http::fake(['example.test/*' => Http::response([], 422)]);
    $this->postJson(route('flows.run', $flow->id), ['input' => []])->assertOk()->assertJsonPath('status', 'success');
    $page = $this->get(route('metrics.index', ['tab' => 'errors']))->assertOk()->assertSee('http_422');
    expect($page->viewData('current'))->toMatchArray(['done' => 1, 'errors' => 1, 'success' => 1, 'failed' => 0]);
});

test('delivery timeout is separate from actual module execution', function () {
    metricsAdmin();
    Recorder::enqueue('late', 'telegram-send', 'sender', ['source' => 'events']);
    $this->travel(6)->seconds();
    Recorder::deliveryFailed('late', 'queue_timeout');
    Recorder::finish('late', null);
    $this->assertDatabaseHas('metric_events', ['id' => 'late', 'error_code' => 'queue_timeout', 'started_at' => null]);
    expect((int) DB::table('metric_events')->value('wait_ms'))->toBeGreaterThanOrEqual(5999);
    app(Rollups::class)->aggregate();
    expect($this->get(route('metrics.index'))->viewData('current'))->toMatchArray(['unstarted' => 1, 'done' => 0]);
});

test('AI usage records numeric measurements only when responses include usage', function () {
    $owner = metricsAdmin();
    config(['workflows.integration_operators' => [$owner->uuid], 'integration-hub-ai.ai-local.model' => 'demo',
        'metrics.prices' => ['ai-local/demo' => [100, 300]]]);
    $flow = metricsFlow($owner, ['ask' => ['id' => 'ask', 'subsystem' => 'ai-local']]);
    Http::fake(['*' => Http::response(['usage' => ['prompt_tokens' => 22, 'completion_tokens' => 9],
        'choices' => [['message' => ['content' => 'private-answer']]]])]);
    $this->postJson(route('flows.run', $flow->id), ['input' => ['prompt' => 'private-question']])->assertOk()->assertJsonPath('status', 'success');
    $this->assertDatabaseHas('metric_events', ['tokens' => 31, 'cost_micros' => 4900, 'api_calls' => 1]);
    expect(json_encode(DB::table('metric_events')->get()))->not->toContain('private-question', 'private-answer');
});
