<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
    $this->nodes = [
        'send' => ['id' => 'send', 'subsystem' => 'send-data', 'next' => ['done'],
            '_process_options' => ['url' => 'https://example.test/orders', 'method' => 'POST']],
        'done' => ['id' => 'done', 'subsystem' => 'condition'],
    ];
    $this->post(route('flows.store'), ['name' => 'Orders', 'is_active' => 1, 'flow_data' => json_encode($this->nodes)])
        ->assertSessionHasNoErrors();
    $this->flow = Flow::sole();
    $this->stats = route('flows.node-statistics', ['id' => $this->flow->id, 'timezone' => 'Europe/Moscow']);
});

test('node statistics follow the version open in the editor even when a different draft exists', function () {
    $update = route('flows.update', $this->flow);
    foreach (['publish' => 'published', 'draft' => 'draft'] as $action => $node) {
        $this->put($update, [
            'name' => $node, 'publication_action' => $action,
            'flow_data' => json_encode([$node => ['id' => $node, 'subsystem' => 'start']]),
        ])->assertSessionHasNoErrors();
    }

    $this->getJson($this->stats)->assertOk()->assertJsonCount(1)->assertJsonPath('draft.total', 0);
    $this->getJson($this->stats.'&version=2')->assertOk()->assertJsonCount(1)->assertJsonPath('published.total', 0);
    $this->getJson($this->stats.'&version=1')->assertOk()->assertJsonCount(2)->assertJsonPath('send.total', 0);
    $this->getJson($this->stats.'&version=3')->assertNotFound();
});

test('a visit is visible while running and belongs to the local day when the node was entered', function () {
    $this->travelTo(Carbon::parse('2026-12-06 20:59:59', 'UTC'));
    config(['workflows.integration_operators' => [$this->owner->uuid]]);
    $during = null;
    Http::fake(function () use (&$during) {
        $this->travel(1)->second();
        $during = $this->getJson($this->stats);

        return Http::response([]);
    });

    $this->postJson(route('flows.preview'), ['nodes' => $this->nodes, 'input' => [], 'samples' => ['send' => []]])
        ->assertOk()->assertJsonPath('status', 'success');
    $this->getJson($this->stats)->assertOk()->assertJsonPath('send.total', 0)->assertJsonPath('done.total', 0);
    $this->postJson(route('flows.run', $this->flow), ['input' => []])->assertOk()->assertJsonPath('status', 'success');
    $during->assertOk()->assertExactJson([
        'send' => ['active' => 1, 'today' => 0, 'total' => 1, 'errors' => 0],
        'done' => ['active' => 0, 'today' => 0, 'total' => 0, 'errors' => 0],
    ]);
    $this->getJson($this->stats)->assertExactJson([
        'send' => ['active' => 0, 'today' => 0, 'total' => 1, 'errors' => 0],
        'done' => ['active' => 0, 'today' => 1, 'total' => 1, 'errors' => 0],
    ]);

    config(['workflows.integration_operators' => []]);
    $this->postJson(route('flows.run', $this->flow), ['input' => []])->assertForbidden();
    $this->getJson($this->stats)->assertExactJson([
        'send' => ['active' => 0, 'today' => 0, 'total' => 1, 'errors' => 0],
        'done' => ['active' => 0, 'today' => 1, 'total' => 1, 'errors' => 0],
    ]);
});

test('only a live failure increments the error count at the failing node', function () {
    config(['workflows.integration_operators' => [$this->owner->uuid]]);
    Http::fake(['https://example.test/orders' => Http::response([], 500)]);

    $this->postJson(route('flows.preview'), ['nodes' => $this->nodes, 'input' => []])
        ->assertOk()->assertJsonPath('status', 'failed');
    $this->getJson($this->stats)->assertOk()->assertJsonPath('send.errors', 0);
    $this->postJson(route('flows.run', $this->flow), ['input' => []])->assertOk()->assertJsonPath('status', 'failed');
    $this->getJson($this->stats)->assertOk()->assertJsonPath('send.errors', 1)->assertJsonPath('done.errors', 0);
});

test('node statistics include the full legacy history and stay scoped to the flow and owner', function () {
    $this->travelTo(Carbon::parse('2026-12-07 12:00:00', 'UTC'));
    $failedNodeMigration = require database_path('migrations/2026_12_11_102055_add_failed_node_id_to_workflow_runs_table.php');
    $failedNodeMigration->down();
    $rows = [];
    for ($i = 0; $i < 24; $i++) {
        $steps = $i === 0 ? [['id' => 'send'], ['id' => 'done', 'error' => 'Failed']] : [['id' => 'send', 'error' => 'Failed']];
        $rows[] = ['id' => (string) Str::uuid(), 'flow_id' => $this->flow->id, 'source' => 'webhook',
            'status' => 'failed', 'steps' => json_encode($steps),
            'created_at' => $i === 0 ? now() : now()->subDay(), 'updated_at' => now()];
    }
    DB::table('workflow_runs')->insert($rows);
    $migration = require database_path('migrations/2026_12_07_133845_import_workflow_node_visits.php');
    $migration->up();
    $migration->up();
    $failedNodeMigration->up();

    $this->getJson($this->stats)->assertExactJson([
        'send' => ['active' => 0, 'today' => 1, 'total' => 24, 'errors' => 23],
        'done' => ['active' => 0, 'today' => 1, 'total' => 1, 'errors' => 1],
    ]);
    $this->post(route('flows.store'), ['name' => 'Another', 'flow_data' => json_encode($this->nodes)])->assertSessionHasNoErrors();
    $other = Flow::where('name', 'Another')->sole();
    $this->getJson(route('flows.node-statistics', $other))->assertOk()->assertJsonPath('send.total', 0)->assertJsonPath('send.errors', 0);
    $this->actingAs(User::factory()->create())->getJson($this->stats)->assertNotFound();
});
