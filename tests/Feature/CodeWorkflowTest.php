<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use professionalweb\IntegrationHub\Code\Sandbox;
use professionalweb\IntegrationHub\IntegrationHubCommon\Events\EventToProcess;
use professionalweb\IntegrationHub\IntegrationHubCommon\Interfaces\EventData;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Request as EventRequest;

uses(RefreshDatabase::class);

test('code blocks expose the language selector, source editor and result field', function () {
    $catalog = $this->actingAs(User::factory()->create())->getJson(route('api.subsystems.index'))
        ->assertOk()->collect()->keyBy('id');
    expect($catalog['execute-code']['module']['name'])->toBe('Пользовательский код')
        ->and($catalog['execute-code']['options']['language']['choices'])->toBe(['javascript' => 'JavaScript', 'python' => 'Python'])
        ->and($catalog['execute-code']['options']['code']['type'])->toBe('code')
        ->and($catalog['execute-code']['out_fields'])->toHaveKey('result');
});

test('invalid code settings are rejected before a run', function (array $options) {
    $node = ['id' => 'script', 'subsystem' => 'execute-code', '_process_options' => $options];
    $this->actingAs(User::factory()->create())->postJson(route('flows.preview'), ['nodes' => [$node], 'input' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('flow_data');
})->with([
    [['code' => " \n "]],
    [['code' => str_repeat('x', 32769)]],
    [['language' => 'php', 'code' => 'return input']],
]);

test('the conveyor listener returns sandbox output to the supervisor', function () {
    $options = ['language' => 'python', 'code' => 'return input["value"]'];
    $this->mock(Sandbox::class)->shouldReceive('run')->once()->with($options, ['value' => false])->andReturn(['result' => false]);
    $event = new EventToProcess(
        new EventRequest(['body' => ['value' => false]]),
        new ProcessOptions(['subsystem_id' => 'execute-code', 'options' => $options]),
    );
    $output = collect(event($event))->last(fn ($response): bool => $response instanceof EventData);
    expect($output->getData())->toBe(['result' => false]);
});

test('an unavailable Docker image stops execution before starting an interpreter', function () {
    config(['ihub-code.socket' => null]);
    Process::fake(fn () => Process::result(exitCode: 125));
    expect(fn () => app(Sandbox::class)->run(['code' => 'return 1'], []))->toThrow(DomainException::class, 'Проверьте Docker');
    Process::assertDidntRun(fn (PendingProcess $process): bool => $process->command[1] === 'exec');
    Process::assertRan(fn (PendingProcess $process): bool => $process->command[1] === 'rm');
});

test('an unavailable code socket fails without switching to another runtime', function () {
    config(['ihub-code.socket' => sys_get_temp_dir().'/ihub-missing-'.bin2hex(random_bytes(8)).'.sock']);
    Process::fake();
    expect(fn () => app(Sandbox::class)->run(['code' => 'return 1'], []))->toThrow(DomainException::class, 'ihub-code.socket');
    Process::assertNothingRan();
});

test('code runs in preview and after saving with mapped inputs and outputs', function (string $language, string $code) {
    $this->actingAs(User::factory()->create());
    $nodes = [
        'script' => ['id' => 'script', 'subsystem' => 'execute-code', 'next' => ['finish'],
            '_process_options' => ['language' => $language, 'code' => $code], '_mapping' => ['original.price' => 'unit']],
        'finish' => ['id' => 'finish', 'subsystem' => 'default-values', '_mapping' => ['script.result.total' => 'amount']],
    ];
    $input = ['price' => 21, 'code' => 'ignored'];
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => $input])
        ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('output.amount', 42);
    $this->post(route('flows.store'), ['name' => 'Расчёт', 'is_active' => 1, 'flow_data' => json_encode($nodes)])
        ->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::sole()->id), ['input' => $input])
        ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('output.amount', 42);
})->with([
    ['javascript', "console.log('отладка');\nreturn {total: input.unit * 2};"],
    ['python', "print('отладка')\nreturn {'total': input['unit'] * 2}"],
])->skip(fn () => ! env('IHUB_TEST_SANDBOX'), 'Requires a running code sandbox');

test('sandbox failures stop the step', function (string $code, string $message) {
    expect(fn () => app(Sandbox::class)->run(['code' => $code], []))->toThrow(DomainException::class, $message);
})->with([
    ["throw new Error('wrong input');", 'wrong input'],
    ["return 'x'.repeat(70000);", '64 КиБ'],
    ['while (true) {}', '5 секунд'],
])->skip(fn () => ! env('IHUB_TEST_SANDBOX'), 'Requires a running code sandbox');

test('a code step preserves JSON shapes between languages', function () {
    $nodes = [
        'js' => ['id' => 'js', 'subsystem' => 'execute-code', 'next' => ['py'],
            '_process_options' => ['code' => 'return [{}, [], {"0": false}, null];']],
        'py' => ['id' => 'py', 'subsystem' => 'execute-code',
            '_process_options' => ['language' => 'python', 'code' => 'return [type(x).__name__ for x in input["result"]]']],
    ];
    $this->actingAs(User::factory()->create())->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => []])
        ->assertOk()->assertJsonPath('output.result', ['dict', 'list', 'dict', 'NoneType']);
})->skip(fn () => ! env('IHUB_TEST_SANDBOX'), 'Requires a running code sandbox');

test('the runtime has an unprivileged user, read-only root and loopback network only', function () {
    $code = <<<'PYTHON'
import os
return {
    "uid": os.getuid(),
    "root_readonly": bool(os.statvfs("/").f_flag & os.ST_RDONLY),
    "interfaces": os.listdir("/sys/class/net"),
    "app_key_present": "APP_KEY" in os.environ,
}
PYTHON;
    $result = app(Sandbox::class)->run(['language' => 'python', 'code' => $code], [])['result'];
    expect($result['uid'])->toBeGreaterThan(0);
    if (config('ihub-code.socket') === null) {
        expect($result['uid'])->toBe(65534);
    }
    expect($result)->toMatchArray(['root_readonly' => true, 'interfaces' => ['lo'], 'app_key_present' => false]);
})->skip(fn () => ! env('IHUB_TEST_SANDBOX'), 'Requires a running code sandbox');
