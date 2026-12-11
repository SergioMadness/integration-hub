<?php

// Run inside the hub container of a disposable installation, with this file on stdin.
use App\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\DefaultValues\Services\DefaultValuesSubsystem;
use professionalweb\IntegrationHub\IntegrationHubBuffer\Interfaces\CanStartChecker;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as ConveyorRequest;
use professionalweb\IntegrationHub\IntegrationHubDB\Repositories\FlowRepository;
use professionalweb\IntegrationHub\Messenger\Http\Controllers\TelegramController;
use Psr\Http\Message\ResponseInterface;

require getcwd().'/vendor/autoload.php';
$unexpected = static function (Throwable $exception): never {
    // Client, database and bootstrap exceptions can contain credentials.
    fwrite(STDERR, 'Deployment smoke failed with '.$exception::class."\n");
    exit(1);
};
try {
    $app = require getcwd().'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
} catch (Throwable $exception) {
    $unexpected($exception);
}
set_exception_handler($unexpected);

function verify(bool $condition, string $message): void
{
    if (! $condition) {
        fwrite(STDERR, "Deployment smoke failed: {$message}\n");
        exit(1);
    }
}

$id = getenv('IHUB_SMOKE_ID');
$phase = getenv('IHUB_SMOKE_PHASE');
$owner = getenv('IHUB_SMOKE_OWNER');
verify(Str::isUuid($id) && in_array($phase, ['create', 'verify', 'worker-down'], true), 'Set a fixture UUID and the phase create, verify or worker-down.');
if (interface_exists(CanStartChecker::class) && config('buffer.interval') === '' && ! config('buffer.capacity_checks')) {
    verify(app(CanStartChecker::class)->check(), 'The unconfigured buffer delayed a new event.');
    verify(! collect(app(Schedule::class)->events())->contains(fn ($task): bool => str_contains((string) $task->command, 'buffer:start')),
        'The unconfigured buffer registered a Bitrix capacity check.');
}
verify($owner && $owner === config('deployment.operations.default-values'), 'The default-values operation is not assigned to the expected service.');
if ($owner !== config('deployment.hub')) {
    verify(! class_exists(DefaultValuesSubsystem::class), 'The split fixture still has its default-values executor in the hub image.');
}
$host = parse_url(config('app.url'), PHP_URL_HOST);
$jar = new CookieJar;
$client = new Client([
    'cookies' => $jar, 'allow_redirects' => false, 'http_errors' => false, 'timeout' => config('deployment.step_timeout') + 15,
    'proxy' => '', 'curl' => [CURLOPT_CONNECT_TO => ["cp.{$host}:80:web:80", "{$host}:80:web:80"]],
]);
$panel = "http://cp.{$host}";
$public = "http://{$host}";
$request = function (string $method, string $url, array $options = [], int $expected = 200) use ($client, $jar): ResponseInterface {
    $options['headers']['Accept'] ??= 'application/json';
    if ($method === 'POST' && $cookie = $jar->getCookieByName('XSRF-TOKEN')) {
        $options['headers']['X-XSRF-TOKEN'] = rawurldecode($cookie->getValue());
    }
    $response = $client->request($method, $url, $options);
    verify($response->getStatusCode() === $expected, "{$method} ".parse_url($url, PHP_URL_PATH)." returned {$response->getStatusCode()}, expected {$expected}.");

    return $response;
};
$decode = static fn (ResponseInterface $response): array => json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);

$email = "smoke-{$id}@example.invalid";
$password = hash_hmac('sha256', $email, config('app.key'));
if ($phase === 'create') {
    User::create(['name' => 'Deployment smoke test', 'email' => $email, 'password' => $password]);
}
$user = User::where('email', $email)->sole();
$request('GET', $panel.'/login');
$request('POST', $panel.'/login', ['form_params' => ['email' => $email, 'password' => $password]], 302);
$catalog = array_column($decode($request('GET', $panel.'/api/subsystems')), null, 'id');
verify(isset($catalog['default-values']['options']['map']), 'The editor did not return the default-values schema.');

if ($phase === 'create') {
    $nodes = [
        'start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['fill']],
        'fill' => ['id' => 'fill', 'subsystem' => 'default-values', '_process_options' => ['map' => ['receipt' => 'delivered']]],
    ];
    $request('POST', $panel.'/flows', ['form_params' => [
        'name' => 'Deployment smoke test', 'publication_action' => 'publish', 'is_active' => '1', 'is_default' => '1',
        'flow_data' => json_encode($nodes, JSON_THROW_ON_ERROR),
    ]], 302);
}
$flow = Flow::where('owner_id', $user->uuid)->sole();
$repository = app(FlowRepository::class);
$filter = ['id' => $flow->id];
for ($read = 0; $read < 2; $read++) {
    verify($repository->model($flow->id)?->is($flow) && $repository->get($filter)->sole()->is($flow),
        'Repeated repository reads did not return the flow model.');
    verify($repository->count($filter) === 1, 'The cached flow count is incorrect.');
}
verify((int) $flow->published_version === 1, 'The saved flow was republished during the topology change.');
$before = $decode($request('GET', $panel."/flows/{$flow->id}/runs"));
verify($phase !== 'verify' || count($before) >= 2, 'The previous deployment run history is missing.');
$input = ['reference' => (string) Str::uuid()];
$token = $decode($request('POST', $panel."/flows/{$flow->id}/webhook-token"))['token'];
$webhook = $public."/api/workflows/{$flow->id}/run";
$delivery = ['headers' => ['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => $input['reference']], 'json' => $input];
if ($phase === 'worker-down') {
    verify($owner !== config('deployment.hub'), 'The outage check requires a detached worker.');
    $failed = $decode($request('POST', $webhook, $delivery, 422));
    verify($failed['status'] === 'failed' && $failed['step']['id'] === 'fill' && str_contains($failed['step']['error'], $owner),
        'The webhook did not identify the unavailable module service.');
    $replay = $decode($request('POST', $webhook, $delivery, 422));
    verify($replay['run_id'] === $failed['run_id'], 'Replaying a failed webhook created a new run.');
    echo "The unavailable service was recorded on run {$failed['run_id']}.\n";
    exit(0);
}
$manual = $decode($request('POST', $panel."/flows/{$flow->id}/run", ['json' => ['input' => $input]]));
$expected = $input + ['receipt' => 'delivered'];
verify($manual['status'] === 'success' && $manual['output'] == $expected, 'Editor execution returned an unexpected result.');
$result = $decode($request('POST', $webhook, $delivery));
verify($result['status'] === 'success' && $result['output'] == $expected, 'Webhook execution returned an unexpected result.');
$replay = $decode($request('POST', $webhook, $delivery));
verify($replay['run_id'] === $result['run_id'], 'A repeated webhook created a second run.');
$history = $decode($request('GET', $panel."/flows/{$flow->id}/runs"));
verify(count(array_intersect(array_column($history, 'id'), [$manual['run_id'], $result['run_id']])) === 2, 'The history is missing a completed run.');

if (isset($catalog['telegram-send'])) {
    if (config('deployment.operations.telegram-send') !== config('deployment.hub')) {
        verify(! class_exists(TelegramController::class), 'The split fixture still has a Telegram callback controller in the hub image.');
    }
    // A lookup of an unused callback code exercises the public route and database without contacting Telegram.
    $callback = $decode($request('GET', $public.'/api/v1/tg/'.Str::uuid(), [], 404));
    verify(($callback['message'] ?? null) === 'Unknown Telegram callback code', 'The request did not reach the Telegram callback controller.');
}
if (getenv('IHUB_SMOKE_INTAKE') === '1') {
    verify($flow->is_default, 'The API intake fixture must be published as its owner’s default flow.');
    $key = hash_hmac('sha256', 'intake-'.$id, config('app.key'));
    DB::table('api_clients')->insertOrIgnore([
        'id' => $id, 'owner_id' => $user->uuid, 'key' => $key, 'name' => 'Deployment smoke test',
    ]);
    $accepted = $decode($request('POST', $public.'/api/v1/events', [
        'headers' => ['Authorization' => 'Bearer '.$key], 'json' => $input,
    ]));
    $deadline = microtime(true) + 35;
    do {
        $event = ConveyorRequest::whereKey($accepted['id'])->firstOrFail();
        if (in_array($event->status, ['success', 'failed', 'need_another_attempt'], true)) {
            break;
        }
        usleep(200_000);
    } while (microtime(true) < $deadline);
    verify($event->status === 'success' && ($event->body['start'] ?? null) == $input && ($event->body['fill'] ?? null) == $expected,
        "Event {$event->id} did not complete with the expected data (status {$event->status}).");
    echo "Event {$event->id}: intake, supervisor and callback succeeded.\n";
}
echo "Flow {$flow->id}: editor and webhook succeeded using {$owner}.\n";
