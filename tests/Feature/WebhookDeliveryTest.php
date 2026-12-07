<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

test('a delivery already in progress or completed calls the integration and consumes quota only once', function (int $upstreamStatus) {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    config(['workflows.integration_operators' => [$owner->uuid]]);
    $nodes = ['send' => ['id' => 'send', 'subsystem' => 'send-data', '_process_options' => ['method' => 'POST', 'url' => 'https://orders.test/accept']]];
    $this->post(route('flows.store'), ['name' => 'Orders', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $hook = route('flows.webhook', $flow->id);
    $token = $this->postJson(route('flows.webhook-token', $flow->id))->json('token');
    $headers = ['Authorization' => "Bearer {$token}", 'Idempotency-Key' => 'order-25'];
    $input = ['order' => 25];
    $inProgress = null;
    Http::fake(function () use ($hook, $input, $headers, $upstreamStatus, &$inProgress) {
        $inProgress = $this->postJson($hook, $input, $headers)->assertStatus(202)->assertJsonPath('status', 'running')->json('run_id');

        return Http::response(['receipt' => 'customer-receipt'], $upstreamStatus);
    });

    $status = $upstreamStatus === 200 ? 200 : 422;
    $first = $this->postJson($hook, $input, $headers)->assertStatus($status)->json();
    expect($first['run_id'])->toBe($inProgress);
    $this->postJson($hook, $input, $headers)->assertStatus($status)->assertExactJson($first);
    $this->postJson($hook, ['order' => 26], $headers)->assertConflict();
    $this->postJson($hook, $input, ['Authorization' => 'Bearer revoked', 'Idempotency-Key' => 'order-25'])->assertNotFound();
    Http::assertSentCount(1);
    expect(DB::table('billing_usage')->count())->toBe(1)
        ->and((int) DB::table('billing_usage')->value('steps'))->toBe(1)
        ->and(DB::table('workflow_runs')->count())->toBe(1)
        ->and((string) DB::table('workflow_runs')->value('delivery_output'))->not->toContain('customer-receipt');
})->with([200, 500]);

test('delivery keys belong to one flow and remain optional', function () {
    $this->actingAs(User::factory()->create());
    foreach (['First', 'Second'] as $name) {
        $this->post(route('flows.store'), [
            'name' => $name, 'is_active' => 1, 'flow_data' => json_encode(['start' => ['id' => 'start', 'subsystem' => 'start']]),
        ])->assertSessionHasNoErrors();
        $flow = Flow::where('name', $name)->firstOrFail();
        $token = $this->postJson(route('flows.webhook-token', $flow->id))->json('token');
        $hook = route('flows.webhook', $flow->id);
        $this->withToken($token)->postJson($hook, ['id' => 1], ['Idempotency-Key' => 'event-1'])->assertOk();
    }
    $this->withToken($token)->postJson($hook, ['id' => 1], ['Idempotency-Key' => str_repeat('k', 256)])->assertUnprocessable();
    $this->withToken($token)->postJson($hook, ['id' => 1])->assertOk();
    $this->withToken($token)->postJson($hook, ['id' => 1])->assertOk();
    expect(DB::table('workflow_runs')->count())->toBe(4);
});
