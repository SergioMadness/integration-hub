<?php

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use Symfony\Component\Process\Process;
use Tests\TestCase;

uses(TestCase::class, DatabaseTruncation::class);

test('two simultaneous PostgreSQL webhook requests reserve one run', function () {
    expect(DB::getDriverName())->toBe('pgsql');
    $this->actingAs(User::factory()->create());
    $this->post(route('flows.store'), [
        'name' => 'Concurrent delivery', 'is_active' => 1,
        'flow_data' => json_encode(['start' => ['id' => 'start', 'subsystem' => 'start']]),
    ])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $token = $this->postJson(route('flows.webhook-token', $flow->id))->json('token');
    $request = json_encode(['url' => route('flows.webhook', $flow->id), 'token' => $token], JSON_THROW_ON_ERROR);
    $workers = [];
    $application = 'ihub-race-'.$flow->id;
    try {
        DB::transaction(function () use ($flow, $request, $application, &$workers): void {
            Flow::whereKey($flow->id)->lockForUpdate()->firstOrFail();
            for ($i = 0; $i < 2; $i++) {
                $worker = new Process([PHP_BINARY, 'tests/Fixtures/webhook-worker.php'], base_path(), [
                    'APP_ENV' => 'testing', 'APP_KEY' => config('app.key'), 'CACHE_STORE' => 'array',
                    'DB_CONNECTION' => 'pgsql', 'DB_URL' => '', 'DB_HOST' => DB::getConfig('host'),
                    'DB_PORT' => (string) DB::getConfig('port'), 'DB_DATABASE' => DB::getDatabaseName(),
                    'DB_USERNAME' => DB::getConfig('username'), 'DB_PASSWORD' => DB::getConfig('password'),
                    'PGAPPNAME' => $application,
                ], $request, 30);
                $workers[] = $worker;
                $worker->start();
            }
            // Release the flow only after both independent database sessions are blocked on it.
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
                    ->where('wait_event_type', 'Lock')->count();
                if ($waiting === 2) {
                    break;
                }
                usleep(50_000);
            } while (hrtime(true) < $deadline);
            expect($waiting)->toBe(2);
        });
        $ids = [];
        foreach ($workers as $worker) {
            $worker->wait();
            expect($worker->isSuccessful())->toBeTrue($worker->getErrorOutput());
            $result = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            expect($result['status'])->toBeIn(['running', 'success']);
            $ids[] = $result['run_id'];
        }
        expect($ids[0])->toBe($ids[1])
            ->and(DB::table('workflow_runs')->count())->toBe(1)
            ->and(DB::table('billing_usage')->count())->toBe(1)
            ->and((int) DB::table('billing_usage')->value('steps'))->toBe(1);
    } finally {
        foreach ($workers as $worker) {
            $worker->stop();
        }
    }
});
