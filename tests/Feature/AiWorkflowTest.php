<?php

use App\Models\User;
use App\Workflows\WorkflowDefinitions;
use App\Workflows\WorkflowRunner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

function runAiStep(string $operation, array $options, array $input = []): array
{
    $graph = app(WorkflowDefinitions::class)->graph([
        'ask' => ['id' => 'ask', 'subsystem' => $operation, '_process_options' => $options],
    ]);

    return app(WorkflowRunner::class)->run($graph, $input, false, [], true);
}

test('the editor lists all AI providers and a saved flow maps the answer to its next step', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner);
    $catalog = $this->getJson(route('api.subsystems.index'))->assertOk()->collect()->keyBy('id');
    foreach (['ai-openai', 'ai-claude-code', 'ai-yandexgpt', 'ai-local'] as $id) {
        expect($catalog[$id]['module']['name'])->toBe('Искусственный интеллект')
            ->and($catalog[$id]['available_fields'])->toHaveKey('prompt')
            ->and($catalog[$id]['out_fields'])->toHaveKey('ai_response');
    }

    $nodes = [
        'ask' => ['id' => 'ask', 'subsystem' => 'ai-local', 'next' => ['finish'], '_mapping' => ['original.question' => 'prompt']],
        'finish' => ['id' => 'finish', 'subsystem' => 'default-values', '_mapping' => ['ask.ai_response' => 'answer']],
    ];
    $input = ['question' => 'Какая валюта в Японии?'];
    config(['integration-hub-ai.ai-local.model' => 'local-model']);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Иена']]]])]);
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => $input, 'samples' => ['ask' => ['ai_response' => 'пример']]])
        ->assertOk()->assertJsonPath('output.answer', 'пример');
    $this->post(route('flows.store'), ['name' => 'ИИ', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $url = route('flows.run', Flow::sole()->id);
    $this->postJson($url, ['input' => $input])->assertForbidden();
    Http::assertNothingSent();
    config(['workflows.integration_operators' => [$owner->uuid]]);
    $this->postJson($url, ['input' => $input])->assertOk()->assertJsonPath('output.answer', 'Иена');
    Http::assertSentCount(1);
});

test('each HTTP operation sends only the selected messages and its own credentials', function (string $id, string $url, string $model, ?string $authorization) {
    config([
        'integration-hub-ai.ai-openai.api_key' => 'openai-test',
        'integration-hub-ai.ai-yandexgpt.api_key' => 'yandex-test',
        'integration-hub-ai.ai-yandexgpt.folder_id' => 'folder',
        'integration-hub-ai.ai-local.api_key' => null,
        'integration-hub-ai.ai-local.base_url' => 'http://localhost:8000/v1/',
    ]);
    Http::fake([$url => Http::response(['choices' => [['message' => ['content' => '42']]]])]);
    Http::preventStrayRequests();

    $input = ['prompt' => '6 × 7?', 'internal' => 'keep', 'base_url' => 'https://ignored.invalid'];
    $result = runAiStep($id, ['prompt' => 'fallback', 'system_prompt' => 'Answer briefly', 'model' => 'my-model'], $input);
    expect($result['output'])->toBe($input + ['ai_response' => '42']);
    Http::assertSent(fn (Request $request): bool => $request->url() === $url
        && $request->method() === 'POST'
        && $request->header('Authorization') === ($authorization === null ? [] : [$authorization])
        && $request->header('OpenAI-Project') === ($id === 'ai-yandexgpt' ? ['folder'] : [])
        && $request->data() === ['model' => $model, 'messages' => [
            ['role' => 'system', 'content' => 'Answer briefly'], ['role' => 'user', 'content' => '6 × 7?'],
        ]]);
})->with([
    ['ai-openai', 'https://api.openai.com/v1/chat/completions', 'my-model', 'Bearer openai-test'],
    ['ai-yandexgpt', 'https://ai.api.cloud.yandex.net/v1/chat/completions', 'gpt://folder/my-model', 'Api-Key yandex-test'],
    ['ai-local', 'http://localhost:8000/v1/chat/completions', 'my-model', null],
]);

test('Claude Code receives the prompt on stdin and returns its result field', function () {
    config(['integration-hub-ai.ai-claude-code.api_key' => 'claude-test']);
    Process::fake(['*' => Process::result('{"is_error":false,"result":"ответ"}')]);
    $prompt = "--version\nСохрани пробелы";
    $result = runAiStep('ai-claude-code', ['system_prompt' => 'Будь краток', 'prompt' => $prompt]);
    expect($result['output']['ai_response'])->toBe('ответ');
    Process::assertRan(function (PendingProcess $process) use ($prompt): bool {
        return $process->input === $prompt."\n"
            && ! in_array($prompt, $process->command, true)
            && in_array('--system-prompt=Будь краток', $process->command, true)
            && $process->command[array_search('--tools', $process->command, true) + 1] === ''
            && $process->environment['ANTHROPIC_API_KEY'] === 'claude-test';
    });
});

test('an order summary sends its mapped fields as JSON and preserves their original values', function () {
    config(['integration-hub-ai.ai-openai.api_key' => 'test']);
    Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'Сводка']]]])]);
    $order = ['сумма' => 1200, 'валюта' => 'RUB'];
    $result = runAiStep('ai-openai', ['system_prompt' => 'Составь сводку'], ['prompt' => $order, 'private' => 'skip']);
    expect($result['output']['prompt'])->toBe($order);
    Http::assertSent(fn (Request $request): bool => $request['messages'] === [
        ['role' => 'system', 'content' => 'Составь сводку'],
        ['role' => 'user', 'content' => '{"сумма":1200,"валюта":"RUB"}'],
    ]);
});

test('provider failures stop the workflow without returning raw provider output', function (string $id, int $status, string $body, int $exitCode = 0) {
    config(['integration-hub-ai.ai-openai.api_key' => 'test', 'integration-hub-ai.ai-claude-code.api_key' => 'test']);
    Http::fake(['*' => Http::response($body, $status)]);
    Process::fake(['*' => Process::result($body, exitCode: $exitCode)]);
    $result = runAiStep($id, ['prompt' => 'hello']);
    expect($result['status'])->toBe('failed')
        ->and($result['steps'][0]['error'])->not->toContain('private-provider-details');
})->with([
    ['ai-openai', 429, 'private-provider-details'],
    ['ai-openai', 200, '{"choices":[]}'],
    ['ai-claude-code', 200, '{"is_error":true,"result":"private-provider-details"}'],
    ['ai-claude-code', 200, 'private-provider-details', 1],
]);

test('missing prompt, local model or cloud credentials fail before any request', function () {
    config(['integration-hub-ai.ai-openai.api_key' => null, 'integration-hub-ai.ai-local.model' => null]);
    Http::fake();
    expect(runAiStep('ai-openai', [], [])['steps'][0]['error'])->toContain('prompt')
        ->and(runAiStep('ai-openai', ['prompt' => 'hello'])['steps'][0]['error'])->toContain('API-ключ')
        ->and(runAiStep('ai-local', ['prompt' => 'hello'])['steps'][0]['error'])->toContain('модели');
    Http::assertNothingSent();
});
