<?php

use App\Workflows\Monitoring;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as ConveyorRequest;
use professionalweb\IntegrationHub\Metrics\Recorder;

uses(RefreshDatabase::class);

test('conveyor starts once when work actually begins and completes even after several steps', function () {
    $event = new ConveyorRequest(['body' => [], 'request_type' => 'metrics']);
    $event->incrementing = false;
    $event->save();
    $this->assertDatabaseCount('metric_events', 0);
    $flow = (string) Str::uuid();
    $event->setStatus(EventData::STATUS_QUEUE)->setNextStep($flow, 'first')->save();
    $event->save();
    $event->move()->setNextStep($flow, 'second')->save();
    $this->assertDatabaseCount('metric_events', 1);
    $this->travel(12)->minutes();
    expect(app(Monitoring::class)->active())->toMatchArray(['active' => 1, 'stuck' => 1]);
    $event->setStatus(EventData::STATUS_SUCCESS)->save();
    $this->assertDatabaseHas('metric_events', ['request_id' => $event->id, 'kind' => 'process', 'status' => 'success']);
});

test('scrapes are private, report worker state and never include tenant identifiers', function () {
    $owner = (string) Str::uuid();
    $url = route('metrics.scrape');
    $this->get($url)->assertNotFound();
    config(['metrics.scrape_token' => 'test-only']);
    $this->withToken('invalid')->withHeader('IHUB_INTERNAL_METRICS', '1')->get($url)->assertNotFound();
    $monitoring = app(Monitoring::class);
    $monitoring->heartbeat();
    Recorder::enqueue('unique', 'telegram-send', 'hub', ['source' => 'webhook', 'owner_id' => $owner]);
    $this->withToken('test-only')->get($url)->assertOk()->assertSee('ihub_workers{service="hub"} 1', false)
        ->assertSee('ihub_waiting{service="hub"} 1', false)->assertDontSee($owner);
    $this->travel(4)->minutes();
    expect($monitoring->workers())->toBeEmpty();
});

test('sampling detects rising backlog and throttles module error notifications', function () {
    config(['metrics.bot_token' => 'fake-token', 'metrics.chat_id' => 'test', 'metrics.min_samples' => 1]);
    Http::preventStrayRequests();
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    $monitoring = app(Monitoring::class);
    $monitoring->heartbeat();
    Recorder::enqueue('fail', 'telegram-send', 'hub', ['source' => 'manual']);
    Recorder::finish('fail', 'http_429');
    $this->artisan('metrics:sample', ['--dry-run' => true])->assertSuccessful();
    Http::assertNothingSent();
    $this->artisan('metrics:sample')->assertSuccessful();
    $this->artisan('metrics:sample')->assertSuccessful();
    Http::assertSentCount(1);
    foreach (range(1, 5) as $i) {
        $this->travel(1)->minute();
        Recorder::enqueue("queued-$i", 'telegram-send', 'hub', ['source' => 'manual']);
        $alerts = $monitoring->sample();
    }
    expect($alerts)->toHaveKeys(['queue', 'module.messenger']);
    expect(DB::table('metric_samples')->count())->toBe(6);
});
