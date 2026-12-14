<?php

use App\Jobs\RunScheduledWorkflow;
use App\Models\User;
use App\Workflows\WorkflowRunner;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo('2026-12-14 06:00:12 UTC');
    $this->actingAs(User::factory()->create());
    $this->payload = [
        'name' => 'По расписанию', 'is_active' => 1, 'publication_action' => 'publish',
        'flow_data' => json_encode(['start' => ['id' => 'start', 'subsystem' => 'start']]),
        'schedule_cron' => '* * * * *',
    ];
});

test('the scheduler checks the current minute on every tick and charges once per scheduled run', function () {
    $task = collect(app(Schedule::class)->events())->sole(fn ($event) => str_contains((string) $event->command, 'workflow:run-due'));
    expect($task->expression)->toBe('* * * * *');
    $this->post(route('flows.store'), $this->payload)->assertSessionHasNoErrors();
    $flow = Flow::sole();
    expect($flow->schedule_timezone)->toBe('UTC');

    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->travelTo('2026-12-14 06:00:59 UTC');
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->assertDatabaseCount('workflow_runs', 1);
    $this->assertDatabaseHas('billing_usage', ['source' => 'schedule', 'flow_id' => $flow->id, 'steps' => 1]);
    $this->getJson(route('flows.runs', $flow->id))->assertOk()->assertJsonPath('0.source', 'schedule')
        ->assertJsonPath('0.status', 'success')->assertJsonPath('0.flow_version', 1);

    $this->travel(1)->second();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->assertDatabaseCount('workflow_runs', 2);
    $this->assertDatabaseCount('billing_usage', 2);
    expect($flow->fresh()->editor_revision)->toBe($flow->editor_revision);
});

test('only a due published active workflow in its own timezone is queued', function () {
    Queue::fake();
    $cron = '*/15 9 * * MON-FRI';
    $this->post(route('flows.store'), ['schedule_cron' => $cron, 'schedule_timezone' => 'Europe/Moscow'] + $this->payload)->assertSessionHasNoErrors();
    $due = Flow::sole();
    foreach ([
        ['schedule_cron' => $cron, 'schedule_timezone' => 'UTC'],
        ['schedule_cron' => null],
        ['is_active' => 0],
        ['publication_action' => 'draft'],
        ['name' => 'Удалённый'],
    ] as $attributes) {
        $this->post(route('flows.store'), $attributes + $this->payload)->assertSessionHasNoErrors();
    }
    $this->delete(route('flows.destroy', Flow::where('name', 'Удалённый')->sole()))->assertRedirect();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->travel(1)->minute();
    $this->artisan('workflow:run-due')->assertSuccessful();
    Queue::assertPushed(RunScheduledWorkflow::class, 1);
    Queue::assertPushed(RunScheduledWorkflow::class, fn ($job) => $job->flowId === $due->id && $job->version === 1);
});

test('a schedule belongs to the published version and can be cleared and restored', function () {
    $this->get(route('flows.create'))->assertOk()->assertSee('Запуск по расписанию')->assertSee('name="schedule_cron"', false);
    $settings = ['schedule_cron' => '0 9 * * 1-5', 'schedule_timezone' => 'Europe/Moscow'];
    $this->post(route('flows.store'), ['publication_action' => 'draft'] + $settings + $this->payload)->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $update = route('flows.update', $flow);
    expect($flow->schedule_cron)->toBeNull();
    $this->get(route('flows.edit', $flow))->assertOk()->assertSee('value="0 9 * * 1-5"', false)
        ->assertSee('<option selected>Europe/Moscow</option>', false);
    $this->put($update, $settings + $this->payload)->assertSessionHasNoErrors();
    $this->get(route('flows.index'))->assertOk()->assertSee('0 9 * * 1-5')->assertSee('Europe/Moscow');
    $disabled = ['schedule_cron' => '', 'schedule_timezone' => 'UTC'] + $this->payload;
    $this->put($update, ['publication_action' => 'draft'] + $disabled)->assertSessionHasNoErrors();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->assertDatabaseHas('workflow_runs', ['flow_id' => $flow->id, 'flow_version' => 1]);
    $this->put($update, $disabled)->assertSessionHasNoErrors();
    expect($flow->refresh()->schedule_cron)->toBeNull()->and($flow->schedule_timezone)->toBeNull();
    $this->travel(1)->day();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->assertDatabaseCount('workflow_runs', 1);
    $this->post(route('flows.versions.restore', [$flow, 1]), ['editor_revision' => 4])->assertSessionHasNoErrors();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->assertDatabaseHas('workflow_runs', ['flow_id' => $flow->id, 'flow_version' => 3]);
});

test('the schedule editor previews future dates in the chosen timezone without starting a workflow', function () {
    $this->get(route('flows.create'))->assertOk()->assertSee('По дням недели')->assertSee('Время запуска')
        ->assertSee('Последний день')->assertSee('Ближайшие запуски');
    $url = route('flows.schedule.preview');
    $this->postJson($url, ['schedule_cron' => '0 9 * * 1,3,5', 'schedule_timezone' => 'Europe/Moscow'])
        ->assertOk()->assertExactJson(['Ср, 16 декабря 2026, 09:00', 'Пт, 18 декабря 2026, 09:00', 'Пн, 21 декабря 2026, 09:00']);
    $this->postJson($url, ['schedule_cron' => '0 9 * * 1,3,5', 'schedule_timezone' => 'UTC'])
        ->assertOk()->assertJsonPath('0', 'Пн, 14 декабря 2026, 09:00');
    $this->postJson($url, ['schedule_cron' => '30 18 L * *', 'schedule_timezone' => 'Europe/Moscow'])
        ->assertOk()->assertJsonPath('2', 'Вс, 28 февраля 2027, 18:30');
    $this->postJson($url, ['schedule_cron' => '* * * * * *', 'schedule_timezone' => 'bad'])
        ->assertUnprocessable()->assertJsonValidationErrors(['schedule_cron', 'schedule_timezone']);
    $this->assertDatabaseCount('workflow_runs', 0);
    $this->assertDatabaseCount('flow', 0);
});

test('a queued job cannot start a newer publication, repeat a minute or run after deletion', function () {
    Queue::fake();
    $this->post(route('flows.store'), $this->payload)->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $runner = app(WorkflowRunner::class);
    $this->artisan('workflow:run-due')->assertSuccessful();
    $first = Queue::pushed(RunScheduledWorkflow::class)->sole();
    $this->put(route('flows.update', $flow), $this->payload)->assertSessionHasNoErrors();
    $first->handle($runner);
    $this->assertDatabaseCount('workflow_runs', 0);
    $this->artisan('workflow:run-due')->assertSuccessful();
    $second = Queue::pushed(RunScheduledWorkflow::class)->last();
    $second->handle($runner);
    $second->handle($runner);
    $this->assertDatabaseCount('workflow_runs', 1);
    $this->assertDatabaseCount('billing_usage', 1);
    $this->travel(1)->minute();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->delete(route('flows.destroy', $flow))->assertRedirect();
    Queue::pushed(RunScheduledWorkflow::class)->last()->handle($runner);
    $this->assertDatabaseCount('workflow_runs', 1);
});

test('delayed deliveries do not cause a burst of runs when the worker resumes', function () {
    Queue::fake();
    $this->post(route('flows.store'), $this->payload)->assertSessionHasNoErrors();
    $this->artisan('workflow:run-due')->assertSuccessful();
    $this->travel(1)->minute();
    $this->artisan('workflow:run-due')->assertSuccessful();
    Queue::assertPushed(RunScheduledWorkflow::class, 2);
    foreach (Queue::pushed(RunScheduledWorkflow::class) as $job) {
        $job->handle(app(WorkflowRunner::class));
    }
    $this->assertDatabaseCount('workflow_runs', 1);
    $this->postJson(route('flows.run', Flow::sole()), ['input' => []])->assertOk();
    $this->assertDatabaseCount('workflow_runs', 2);
});

test('the scheduler respects the owner plan and rolls back a rejected reservation', function () {
    $this->post(route('flows.store'), $this->payload)->assertSessionHasNoErrors();
    config(['billing.require_plan' => true]);
    $this->artisan('workflow:run-due')->assertFailed();
    expect(Flow::sole()->last_scheduled_at)->toBeNull();
    $this->assertDatabaseCount('workflow_runs', 0);
    $this->assertDatabaseCount('billing_usage', 0);
});

test('invalid cron schedules are rejected before publishing', function (string $expression) {
    $this->postJson(route('flows.store'), ['schedule_cron' => $expression] + $this->payload)
        ->assertUnprocessable()->assertJsonValidationErrors('schedule_cron');
    $this->assertDatabaseCount('flow', 0);
})->with(['* * * *', '*/10 * * * * *', '60 * * * *', '0 24 * * *', '*/0 * * * *', '*/-1 * * * *', '*/2/3 * * * *', '0 0 31 2 *', '50-10 * * * *', '@hourly']);

test('an invalid timezone cannot be saved', function () {
    $this->postJson(route('flows.store'), ['schedule_timezone' => 'Unknown/Zone'] + $this->payload)
        ->assertUnprocessable()->assertJsonValidationErrors('schedule_timezone');
});

test('a malformed stored schedule does not prevent the other workflows from running', function () {
    $this->post(route('flows.store'), $this->payload)->assertSessionHasNoErrors();
    $this->post(route('flows.store'), $this->payload)->assertSessionHasNoErrors();
    $ids = Flow::orderBy('id')->pluck('id');
    DB::table('flow')->where('id', $ids[0])->update(['schedule_cron' => 'bad']);
    $this->artisan('workflow:run-due')->assertFailed();
    $this->assertDatabaseHas('workflow_runs', ['flow_id' => $ids[1], 'status' => 'success']);
});
