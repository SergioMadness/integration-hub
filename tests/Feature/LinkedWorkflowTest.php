<?php

use App\Billing\BillingOrder;
use App\Billing\Tariff;
use App\Models\User;
use App\Workflows\ConveyorModule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventRequest;
use professionalweb\IntegrationHub\Supervisor\Models\IterationOptions;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->actingAs($this->owner);
});

function saveLinkedFlow(string $name, array $nodes): Flow
{
    test()->post(route('flows.store'), ['name' => $name, 'is_active' => 1, 'flow_data' => json_encode($nodes)])
        ->assertSessionHasNoErrors();

    return Flow::where('name', $name)->sole();
}

function callFlow(Flow $target, string $id = 'call'): array
{
    return ['id' => $id, 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $target->id]];
}

function callEach(Flow $target): array
{
    $node = callFlow($target);
    $node['_process_options']['for_each'] = true;

    return $node;
}

test('a subprocess iterates mapped inputs in order as a single parent step', function () {
    $child = saveLinkedFlow('One file', [
        'start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['out']],
        'out' => ['id' => 'out', 'subsystem' => 'condition'],
    ]);
    $nodes = [
        'call' => callEach($child) + ['_mapping' => ['original.files' => 'items', 'original.key' => 'issue_key'], 'next' => ['end']],
        'end' => ['id' => 'end', 'subsystem' => 'condition', '_mapping' => ['call.results' => 'uploads']],
    ];
    $parent = saveLinkedFlow('Ticket', $nodes);
    $input = ['files' => [['url' => 'one'], ['url' => 'two']], 'key' => 'J-1', 'extra' => true];
    $samples = ['call' => ['results' => ['simulated']]];
    $this->postJson(route('flows.preview'), compact('nodes', 'input', 'samples'))
        ->assertOk()->assertJsonPath('output.uploads', ['simulated'])->assertJsonPath('steps.0.simulated', true);
    $this->assertDatabaseCount('workflow_runs', 0);
    $run = $this->postJson(route('flows.run', $parent), compact('input'))->assertOk()->assertJsonPath('status', 'success')
        ->assertJsonCount(2, 'steps')->assertJsonPath('output.uploads', [
            ['item' => ['url' => 'one'], 'index' => 0, 'issue_key' => 'J-1'],
            ['item' => ['url' => 'two'], 'index' => 1, 'issue_key' => 'J-1'],
        ]);
    $ids = $run->json('steps.0.child_run_ids');
    expect(array_unique($ids))->toHaveCount(2);
    $this->getJson(route('flows.runs', $parent))->assertJsonPath('0.steps.0', ['id' => 'call', 'child_run_ids' => $ids]);
    expect(DB::table('workflow_runs')->where('flow_id', $child->id)->whereIn('id', $ids)->count())->toBe(2);
    $this->assertDatabaseCount('billing_usage', 4);
});

test('an empty list skips children and invalid lists fail before any child starts', function () {
    $child = saveLinkedFlow('Child', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    $nodes = ['call' => callEach($child)];
    $parent = saveLinkedFlow('Parent', $nodes);
    $url = route('flows.run', $parent);
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => ['items' => []]])->assertJsonPath('output.results', []);
    $this->postJson($url, ['input' => ['items' => []]])->assertJsonPath('output.results', [])->assertJsonPath('steps.0.child_run_ids', []);
    foreach ([[], ['items' => 'bad'], ['items' => ['url' => 'bad']], ['items' => range(0, IterationOptions::MAX_ITEMS)]] as $input) {
        $this->postJson($url, compact('input'))->assertJsonPath('status', 'failed')
            ->assertJsonPath('steps.0.error', fn (string $error) => str_contains($error, 'items'));
    }
    $this->assertDatabaseMissing('workflow_runs', ['flow_id' => $child->id]);
});

test('iteration failures stop or preserve successful results according to the block setting', function (string $mode, ?array $expected) {
    config(['workflows.integration_operators' => [$this->owner->uuid]]);
    Http::fake(['https://example.test/file' => Http::response([], 500)]);
    $child = saveLinkedFlow('Child', [
        'if' => ['id' => 'if', 'subsystem' => 'condition', 'next' => ['fail'], 'condition' => [
            ['field' => 'original.item', 'operation' => '=', 'value1' => 'bad', 'result' => ['fail']],
        ]],
        'fail' => ['id' => 'fail', 'subsystem' => 'send-data', '_process_options' => ['url' => 'https://example.test/file', 'method' => 'GET']],
    ]);
    $call = callEach($child);
    $call['_process_options'] += ['result_path' => 'item', 'on_item_error' => $mode];
    $parent = saveLinkedFlow('Parent', [
        'call' => $call + ['next' => ['error'], 'condition' => [['operation' => 'on-error', 'result' => ['error']]]],
        'error' => ['id' => 'error', 'subsystem' => 'condition'],
    ]);
    $run = $this->postJson(route('flows.run', $parent), ['input' => ['items' => ['ok', 'bad', 'last']]])
        ->assertJsonPath('status', 'success')->assertJsonPath('steps.0.failed_indices', [1]);
    $this->getJson(route('flows.runs', $parent))->assertJsonPath('0.steps.0.failed_indices', [1]);
    if ($mode === 'stop') {
        $run->assertJsonPath('steps.0.handled', true)->assertJsonCount(2, 'steps.0.child_run_ids')->assertJsonPath('steps.1.id', 'error')
            ->assertJsonPath('output.error_message', fn (string $error) => str_contains($error, 'Элемент 2'));
        $this->assertDatabaseCount('workflow_runs', 3);
    } else {
        $run->assertJsonCount(1, 'steps')->assertJsonCount(3, 'steps.0.child_run_ids')->assertJsonPath('output.results', $expected);
        $this->assertDatabaseCount('workflow_runs', 4);
    }
})->with([
    ['stop', null], ['continue', ['ok', null, 'last']], ['skip', ['ok', 'last']],
]);

test('invalid iteration options cannot be published', function () {
    $child = saveLinkedFlow('Child', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    foreach (['for_each' => 'true', 'on_item_error' => 'unknown', 'result_path' => 'result..id'] as $key => $value) {
        $node = callEach($child);
        $node['_process_options'][$key] = $value;
        $this->post(route('flows.store'), ['name' => 'Bad', 'is_active' => 1, 'flow_data' => json_encode(['call' => $node])])
            ->assertSessionHasErrors('flow_data');
    }
    $this->assertDatabaseCount('flow', 1);
});

test('new iteration schemas suggest the item and zero-based index as inputs', function () {
    $this->get(route('flows.create', ['iteration' => 1]))->assertOk()
        ->assertViewHas('initial', fn ($nodes) => json_decode($nodes['start']['_ui']['inputTemplate'], true) === ['item' => '', 'index' => 0]);
});

test('the conveyor collects the selected field of each subprocess result', function () {
    $child = saveLinkedFlow('Child', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    $node = callEach($child);
    $node['_process_options']['result_path'] = 'item.file';
    $parent = saveLinkedFlow('Parent', ['call' => $node]);
    $config = ProcessOptions::findOrFail($parent->data['call']['subsystem']);
    $event = new EventRequest;
    $event->setCurrentStep($parent->id, 'call');
    $event->setData(['items' => [['file' => 'a'], ['file' => 'b']]]);
    expect(app(ConveyorModule::class)->process($event, $config))->toBeNull()
        ->and($event->getData())->toBe(['results' => ['a', 'b']]);
});

test('a linked process receives mapped input and returns its output to the parent', function (string $source) {
    $child = saveLinkedFlow('Child', ['tag' => ['id' => 'tag', 'subsystem' => 'default-values', '_process_options' => ['map' => ['tag' => 'done']]]]);
    $nodes = [
        'start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['call']],
        'call' => callFlow($child) + ['_mapping' => ['original.order.id' => 'id'], 'next' => ['end']],
        'end' => ['id' => 'end', 'subsystem' => 'condition', '_mapping' => ['call.tag' => 'status', 'call.id' => 'order']],
    ];
    $parent = saveLinkedFlow('Parent', $nodes);
    $this->get(route('flows.edit', $parent))->assertViewHas('initial', fn ($data) => $data['call']['_process_options']['flow_id'] === $child->id);
    $input = ['order' => ['id' => 42], 'extra' => true];
    $preview = $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => $input, 'samples' => ['call' => ['tag' => 'simulated']]]);
    $preview->assertOk()->assertJsonPath('steps.1.simulated', true)->assertJsonPath('output', ['status' => 'simulated']);
    $this->assertDatabaseCount('workflow_runs', 0);
    if ($source === 'manual') {
        $response = $this->postJson(route('flows.run', $parent), ['input' => $input]);
    } else {
        $token = $this->postJson(route('flows.webhook-token', $parent))->json('token');
        $this->actingAs(User::factory()->create());
        $response = $this->withToken($token)->postJson(route('flows.webhook', $parent), $input);
        $this->actingAs($this->owner);
    }
    $response->assertOk()->assertJsonPath('status', 'success')->assertJsonCount(2, 'output')
        ->assertJsonPath('output.status', 'done')->assertJsonPath('output.order', 42);
    $childRun = $this->getJson(route('flows.runs', $child))->assertJsonCount(1)->assertJsonPath('0.source', 'workflow')->json('0.id');
    $this->getJson(route('flows.runs', $parent))->assertJsonPath('0.source', $source)
        ->assertJsonPath('0.steps.1', ['id' => 'call', 'child_run_id' => $childRun]);
    $this->assertDatabaseHas('billing_usage', ['id' => $childRun, 'owner_id' => $this->owner->uuid, 'steps' => 1, 'status' => 'success']);
})->with(['manual', 'webhook']);

test('the editor offers only other owned processes and rejects invalid links', function () {
    $own = saveLinkedFlow('Own', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    $visible = saveLinkedFlow('Visible', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    $this->actingAs(User::factory()->create());
    $foreign = saveLinkedFlow('Foreign', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    $this->actingAs($this->owner);
    $catalog = $this->getJson(route('api.subsystems.index', ['current_flow' => $own->id]))->assertOk()->collect()->keyBy('id');
    expect($catalog['run-workflow']['options']['flow_id']['choices'])->toBe([$visible->id => 'Visible']);
    foreach ([null, ['id' => $visible->id], $foreign->id, (string) Str::uuid(), $own->id] as $invalid) {
        $nodes = ['call' => ['id' => 'call', 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $invalid]]];
        $this->put(route('flows.update', $own), ['name' => 'Own', 'flow_data' => json_encode($nodes)])->assertSessionHasErrors('flow_data');
    }
    $this->postJson(route('flows.preview'), ['nodes' => ['call' => callFlow($foreign)], 'input' => []])->assertUnprocessable();
});

test('cycles are rejected when editing and stopped at runtime for legacy inline definitions', function () {
    $leaf = saveLinkedFlow('Leaf', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    $middle = saveLinkedFlow('Middle', ['call' => callFlow($leaf)]);
    $root = saveLinkedFlow('Root', ['first' => callFlow($middle, 'first') + ['next' => ['again']], 'again' => callFlow($middle, 'again')]);
    $this->postJson(route('flows.run', $root), ['input' => []])->assertJsonPath('status', 'success');
    $this->assertDatabaseCount('workflow_runs', 5);
    $cycle = ['call' => callFlow($root)];
    $this->put(route('flows.update', $leaf), ['name' => 'Leaf', 'flow_data' => json_encode($cycle)])->assertSessionHasErrors('flow_data');
    $leaf->update(['data' => $cycle]);
    $this->postJson(route('flows.run', $root), ['input' => []])->assertOk()->assertJsonPath('status', 'failed')
        ->assertJsonCount(1, 'steps')->assertJsonPath('steps.0.error', fn ($error) => str_contains($error, 'цикл'));
    expect(DB::table('workflow_runs')->where('status', 'failed')->count())->toBe(3);
    $this->assertDatabaseCount('workflow_runs', 8);
});

test('an unavailable target only fails the branch that calls it', function (string $state) {
    $child = saveLinkedFlow('Child', ['start' => ['id' => 'start', 'subsystem' => 'start']]);
    $parent = saveLinkedFlow('Parent', [
        'split' => ['id' => 'split', 'subsystem' => 'condition', 'next' => ['call'], 'condition' => [
            ['field' => 'original.call', 'operation' => '=', 'value1' => true, 'result' => ['call']],
        ]],
        'call' => callFlow($child),
    ]);
    match ($state) {
        'inactive' => $child->update(['is_active' => false]),
        'deleted' => $child->delete(),
        'foreign' => $child->update(['owner_id' => User::factory()->create()->uuid]),
    };
    $this->postJson(route('flows.run', $parent), ['input' => []])->assertJsonPath('status', 'success')->assertJsonCount(1, 'steps');
    $this->postJson(route('flows.run', $parent), ['input' => ['call' => true]])->assertJsonPath('status', 'failed')->assertJsonPath('steps.1.id', 'call');
    $this->assertDatabaseMissing('workflow_runs', ['flow_id' => $child->id]);
})->with(['inactive', 'deleted', 'foreign']);

test('linked runs enforce the owner integration permissions and tariff', function () {
    Http::fake();
    $child = saveLinkedFlow('External', ['send' => ['id' => 'send', 'subsystem' => 'send-data',
        '_process_options' => ['method' => 'POST', 'url' => 'https://example.test/orders']]]);
    $parent = saveLinkedFlow('Parent', ['call' => callFlow($child)]);
    $this->postJson(route('flows.run', $parent), ['input' => []])->assertForbidden()
        ->assertJsonPath('message', fn ($error) => str_contains($error, '«send»'));
    Http::assertNothingSent();

    $tariff = Tariff::create(['name' => 'Один запуск', 'price_minor' => 100, 'days' => 1, 'run_limit' => 1, 'step_limit' => 10, 'published' => true]);
    $order = new BillingOrder;
    $order->forceFill($tariff->only(['name', 'price_minor', 'days', 'run_limit', 'step_limit']) + ['purchase_key' => (string) Str::uuid(),
        'owner_id' => $this->owner->uuid, 'tariff_id' => $tariff->id, 'status' => 'paid', 'starts_at' => now(), 'ends_at' => now()->addDay()])->save();
    $token = $this->postJson(route('flows.webhook-token', $parent))->json('token');
    $this->withToken($token)->postJson(route('flows.webhook', $parent), ['id' => 1])->assertForbidden();
    expect($order->fresh()->runs_used)->toBe(0)->and($order->fresh()->steps_used)->toBe(0);
    $this->assertDatabaseCount('workflow_runs', 0);
    config(['workflows.integration_operators' => [$this->owner->uuid]]);
    $this->postJson(route('flows.run', $parent), ['input' => []])->assertJsonPath('status', 'failed')
        ->assertJsonPath('steps.0.error', fn ($error) => str_contains($error, 'Лимит'));
    expect($order->fresh()->runs_used)->toBe(1)->and($order->fresh()->steps_used)->toBe(1);
    $this->assertDatabaseCount('workflow_runs', 1);
    Http::assertNothingSent();
});
