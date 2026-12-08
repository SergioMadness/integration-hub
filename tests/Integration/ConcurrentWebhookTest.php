<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class, DatabaseMigrations::class);

function overlappingWebhooks(array $nodes, array $messages, Closure $hold, array $expectedLocks = []): array
{
    expect(DB::getDriverName())->toBe('pgsql');
    test()->actingAs(User::factory()->create());
    test()->post(route('flows.store'), [
        'name' => 'Concurrent delivery', 'is_active' => 1,
        'flow_data' => json_encode($nodes),
    ])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $token = test()->postJson(route('flows.webhook-token', $flow->id))->json('token');
    $endpoint = ['url' => route('flows.webhook', $flow->id), 'token' => $token];
    $workers = [];
    $application = 'ihub-race-'.$flow->id;
    try {
        DB::transaction(function () use ($flow, $endpoint, $messages, $application, $hold, $expectedLocks, &$workers): void {
            $hold($flow);
            foreach ($messages as $message) {
                $worker = new Process([PHP_BINARY, 'tests/Fixtures/webhook-worker.php'], base_path(), [
                    'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'CACHE_STORE' => 'array',
                    'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => DB::getConfig('host'),
                    'DB_PORT' => (string) DB::getConfig('port'), 'DB_DATABASE' => DB::getDatabaseName(),
                    'DB_USERNAME' => DB::getConfig('username'), 'DB_PASSWORD' => DB::getConfig('password'),
                    'PGAPPNAME' => $application,
                ], json_encode($endpoint + $message, JSON_THROW_ON_ERROR), 30);
                $workers[] = $worker;
                $worker->start();
            }
            // Wait until both database connections actually overlap at the intended locks.
            $deadline = hrtime(true) + 10_000_000_000;
            do {
                foreach ($workers as $worker) {
                    if (! $worker->isRunning()) {
                        $output = strip_tags($worker->getErrorOutput().' '.$worker->getOutput());
                        throw new RuntimeException('Webhook worker exited before acquiring the lock. '.substr(trim($output), 0, 350));
                    }
                }
                DB::select('select pg_stat_clear_snapshot()');
                $waiting = DB::table('pg_stat_activity')->where('application_name', $application)
                    ->where('wait_event_type', 'Lock')->orderBy('wait_event')->pluck('wait_event')->all();
                if (count($waiting) === count($workers) && (! $expectedLocks || $waiting === $expectedLocks)) {
                    break;
                }
                usleep(50_000);
            } while (hrtime(true) < $deadline);
            expect($waiting)->toHaveCount(count($workers));
            if ($expectedLocks) {
                expect($waiting)->toBe($expectedLocks);
            }
        });
        $results = [];
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            $results[] = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
    }
}

test('two simultaneous PostgreSQL webhook requests reserve one run', function () {
    $message = ['key' => 'parallel-order', 'body' => ['event' => 1]];
    [$first, $second] = overlappingWebhooks(
        ['start' => ['id' => 'start', 'subsystem' => 'start']],
        [$message, $message],
        fn (Flow $flow) => Flow::whereKey($flow->id)->lockForUpdate()->firstOrFail(),
    );
    expect($first['status'])->toBeIn(['running', 'success'])
        ->and($second['status'])->toBeIn(['running', 'success'])
        ->and($first['run_id'])->toBe($second['run_id'])
        ->and(DB::table('workflow_runs')->count())->toBe(1)
        ->and(DB::table('billing_usage')->count())->toBe(1)
        ->and((int) DB::table('billing_usage')->value('steps'))->toBe(1);
});

test('two different messages in one chat observe consecutive committed states', function () {
    $results = overlappingWebhooks([
        'read' => ['id' => 'read', 'subsystem' => 'read-context', 'next' => ['save']],
        'save' => ['id' => 'save', 'subsystem' => 'save-context', '_mapping' => ['original.turn' => 'state.turn'], 'next' => ['reply']],
        'reply' => ['id' => 'reply', 'subsystem' => 'condition', '_mapping' => ['read.state' => 'before', 'save.state.turn' => 'turn']],
    ], [
        ['key' => 'message-A', 'body' => ['chat_id' => 42, 'turn' => 'A']],
        ['key' => 'message-B', 'body' => ['chat_id' => 42, 'turn' => 'B']],
    ], fn () => DB::statement('lock table workflow_conversations in share mode'), ['advisory', 'relation']);

    expect(array_column($results, 'status'))->toBe(['success', 'success']);
    $turns = collect($results)->pluck('output');
    $first = $turns->sole(fn ($turn) => $turn['before'] === []);
    $second = $turns->sole(fn ($turn) => $turn['before'] !== []);
    expect($second['before']['turn'])->toBe($first['turn'])
        ->and($second['turn'])->not->toBe($first['turn'])
        ->and(DB::table('workflow_conversations')->count())->toBe(1);
});
