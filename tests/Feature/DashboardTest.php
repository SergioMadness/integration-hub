<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

test('signing in on the control panel opens the requested private page', function () {
    $user = User::factory()->create();
    $this->get('http://cp.hub.test/flows')->assertRedirect('http://cp.hub.test/login');
    $this->post('http://cp.hub.test/login', ['email' => $user->email, 'password' => 'password'])
        ->assertRedirect('http://cp.hub.test/flows');
    $this->get('http://cp.hub.test/')->assertOk()->assertViewIs('home');
});

function dashboardFlow(User $owner, string $name): Flow
{
    test()->actingAs($owner)->post(route('flows.store'), [
        'name' => $name, 'is_active' => 1,
        'flow_data' => json_encode(['send' => ['id' => 'send', 'subsystem' => 'start']]),
    ])->assertSessionHasNoErrors();

    return Flow::where('owner_id', $owner->uuid)->where('name', $name)->sole();
}

function dashboardRun(Flow $flow, string $status, string $start, string $end, array $steps = []): string
{
    $id = (string) Str::uuid();
    DB::table('workflow_runs')->insert(['id' => $id, 'flow_id' => $flow->id, 'source' => 'manual',
        'created_at' => $start, 'updated_at' => $end, 'status' => $status, 'steps' => json_encode($steps)]);

    return $id;
}

test('a new owner sees the two starting actions', function () {
    $this->actingAs(User::factory()->create())->get(route('home'))->assertOk()
        ->assertSee('Создайте первый процесс')->assertSee(route('flows.create'))
        ->assertSee(route('flows.create', ['template' => 'orders']))->assertDontSee('Hello World');
});

test('the dashboard counts distinct owner runs at local midnight and groups errors and ongoing node visits', function () {
    $this->travelTo(Carbon::parse('2026-12-06 21:15:00', 'UTC'));
    $owner = User::factory()->create();
    $flow = dashboardFlow($owner, 'Заказы');
    $other = dashboardFlow($owner, 'Доставка');
    $deleted = dashboardFlow($owner, 'Удалённый процесс');
    $foreign = dashboardFlow(User::factory()->create(), 'Чужой процесс');
    $yesterday = '2026-12-06 20:55:00';
    $midnight = '2026-12-06 21:00:00';
    $later = '2026-12-06 21:10:00';
    $steps = [['id' => 'send', 'error' => 'Сервис недоступен']];
    dashboardRun($flow, 'failed', $yesterday, $midnight, $steps);
    dashboardRun($flow, 'failed', $midnight, $later, $steps);
    dashboardRun($other, 'failed', $yesterday, $yesterday, $steps);
    dashboardRun($foreign, 'failed', $midnight, $midnight, [['id' => 'send', 'error' => 'Чужая ошибка']]);
    dashboardRun($deleted, 'failed', $midnight, $midnight, $steps);
    $deleted->delete();
    foreach ([$yesterday, $later] as $start) {
        $id = dashboardRun($flow, 'running', $start, $start);
        DB::table('workflow_node_visits')->insert([
            ['run_id' => $id, 'node_id' => 'start', 'started_at' => $start, 'finished_at' => $start],
            ['run_id' => $id, 'node_id' => 'send', 'started_at' => $start, 'finished_at' => null],
        ]);
    }
    $response = $this->actingAs($owner)->get(route('home', ['timezone' => 'Europe/Moscow']))->assertOk()
        ->assertSee('Узлы в работе')->assertSee('Последние ошибки')->assertSee('Случаев · 2')
        ->assertSee('С ошибкой за всё время')->assertSee('Ошибок за всё время')
        ->assertSee(route('flows.edit', ['flow' => $flow->id, 'node' => 'send']))
        ->assertDontSee('Чужой процесс')->assertDontSee('Чужая ошибка')->assertDontSee('Удалённый процесс');
    $totals = $response->viewData('totals');
    expect((int) $totals->total)->toBe(5)->and((int) $totals->started)->toBe(2)
        ->and((int) $totals->failed)->toBe(2)->and((int) $totals->failed_total)->toBe(3)->and((int) $totals->active)->toBe(2);
    $errors = $response->viewData('recentErrors');
    expect($errors)->toHaveCount(2)->and($errors->first()['count'])->toBe(2)->and($errors->first()['name'])->toBe('Заказы');
    $node = $response->viewData('busyNodes')->sole();
    expect($node->node_id)->toBe('send')->and((int) $node->active)->toBe(2)->and($node->oldest)->toBe($yesterday);
    $row = $response->viewData('flows')->firstWhere('id', $flow->id);
    expect($row->last_status)->toBe('running')->and((int) $row->started_today)->toBe(2)->and((int) $row->failed_total)->toBe(2);

    $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])->get(route('home', ['timezone' => 'UTC']))
        ->assertOk()->assertSee('data-dashboard-content', false)->assertDontSee('<html', false)
        ->assertViewHas('totals', fn ($counts): bool => (int) $counts->started === 5);
});

test('a saved process without any runs has a usable dashboard and no active nodes', function () {
    $owner = User::factory()->create();
    dashboardFlow($owner, 'Новый процесс');
    $this->get(route('home'))->assertOk()->assertSee('Ещё не запускался')->assertSee('Запусков с ошибкой пока нет.')
        ->assertSee('Сейчас ни один узел не выполняется.')
        ->assertViewHas('totals', fn ($counts): bool => (int) $counts->total === 0 && (int) $counts->failed_total === 0);
});
