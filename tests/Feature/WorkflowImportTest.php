<?php

use App\Models\User;
use App\Workflows\WorkflowPublications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use Symfony\Component\Yaml\Yaml;

uses(RefreshDatabase::class);

test('n8n exports become private drafts and retain names, coordinates, field assignments and IF outputs', function () {
    $owner = User::factory()->create();
    $this->get(route('flows.import'))->assertRedirect(route('login'));
    $this->post(route('flows.import.store'))->assertRedirect(route('login'));
    $this->actingAs($owner)->get(route('flows.index'))->assertSee(route('flows.import'));
    $this->get(route('flows.import'))->assertOk()->assertSee('multipart/form-data', false);
    $node = fn ($name, $type, $parameters = []) => compact('name', 'parameters') + ['type' => 'n8n-nodes-base.'.$type, 'position' => [-90, 120]];
    $target = fn ($name) => [['node' => $name, 'type' => 'main', 'index' => 0]];
    $export = ['name' => 'Заказы', 'active' => true, 'nodes' => [
        $node('Вход', 'manualTrigger'),
        $node('Стоимость?', 'if', ['conditions' => ['conditions' => [[
            'leftValue' => '={{ $json.amount }}', 'operator' => ['type' => 'number', 'operation' => 'gte'], 'rightValue' => 100,
        ]]]]),
        $node('Скидка', 'set', ['assignments' => ['assignments' => [
            ['name' => 'total', 'type' => 'number', 'value' => '={{ $json.amount }}'],
            ['name' => 'discount', 'type' => 'number', 'value' => 20],
        ]]]),
        $node('Обычный заказ', 'noOp'), $node('Заметка', 'stickyNote'),
    ], 'connections' => [
        'Вход' => ['main' => [$target('Стоимость?')]],
        'Стоимость?' => ['main' => [$target('Скидка'), $target('Обычный заказ')]],
    ]];
    $this->post(route('flows.import.store'), ['file' => UploadedFile::fake()->createWithContent('orders.json', json_encode($export))])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    expect($flow->owner_id)->toBe($owner->uuid)->and($flow->published_version)->toEqual(0)->and($flow->is_active)->toBeFalsy();
    $nodes = $this->get(route('flows.edit', $flow))->assertOk()->viewData('initial');
    expect($nodes)->toHaveCount(4)->and($nodes['step-1']['_ui'])->toMatchArray(['x' => -90, 'y' => 120, 'label' => 'Вход'])
        ->and($nodes['step-3']['prev'])->toBe(['step-2']);
    $this->put(route('flows.update', $flow), ['name' => $flow->name, 'publication_action' => 'publish', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', $flow), ['input' => ['amount' => 100, 'discount' => 0, 'extra' => true]])
        ->assertOk()->assertJsonPath('output', ['total' => 100, 'discount' => 20]);
    $this->postJson(route('flows.run', $flow), ['input' => ['amount' => 25]])->assertJsonPath('output', ['amount' => 25]);
    $this->actingAs(User::factory()->create())->get(route('flows.edit', $flow))->assertNotFound();
});

test('Dify YAML resolves numeric source IDs, outputs and case handles independently of edge order', function () {
    $yaml = <<<'YAML'
kind: app
app: {name: Проверка, mode: workflow}
workflow:
  graph:
    nodes:
      - id: '100'
        data: {type: start, title: Вход, variables: [{variable: score, type: number}]}
      - id: '200'
        data:
          type: if-else
          cases:
            - case_id: 'true'
              conditions: [{variable_selector: ['100', score], comparison_operator: '≥', value: 10}]
      - id: '300'
        data: {type: end, outputs: [{variable: result, value_selector: ['100', score]}]}
      - id: '400'
        data: {type: answer, answer: "Попробуйте ещё"}
    edges:
      - {source: '200', target: '400', sourceHandle: 'false'}
      - {source: '100', target: '200'}
      - {source: '200', target: '300', sourceHandle: 'true'}
YAML;
    $this->actingAs(User::factory()->create())->post(route('flows.import.store'), [
        'file' => UploadedFile::fake()->createWithContent('score.yml', $yaml),
    ])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $nodes = app(WorkflowPublications::class)->editing($flow)['nodes'];
    expect($flow->name)->toBe('Проверка')->and($nodes['step-1']['_ui']['inputTemplate'])->toBe('{"score":0}');
    foreach ([9 => ['answer' => 'Попробуйте ещё'], 11 => ['result' => 11]] as $score => $output) {
        $this->postJson(route('flows.preview'), ['input' => ['score' => $score, 'extra' => 1], 'nodes' => $nodes])->assertOk()->assertJsonPath('output', $output);
    }
});

test('Dify prompts and code preserve mapped inputs and outputs while requiring explicit review', function () {
    $export = [
        'app' => ['name' => 'Summarize'],
        'workflow' => ['graph' => ['nodes' => [
            ['id' => 'start', 'data' => ['type' => 'start']],
            ['id' => 'model', 'data' => ['type' => 'llm', 'model' => ['provider' => 'langgenius/openai/openai', 'name' => 'example-model'],
                'prompt_template' => [['role' => 'system', 'text' => 'Be concise'], ['role' => 'user', 'text' => 'Topic: {{#start.topic#}}']]]],
            ['id' => 'format', 'data' => ['type' => 'code', 'code_language' => 'python3', 'code' => "def main(text):\n    return {'summary': text}",
                'variables' => [['variable' => 'text', 'value_selector' => ['model', 'text']]]]],
            ['id' => 'end', 'data' => ['type' => 'end', 'outputs' => [['variable' => 'summary', 'value_selector' => ['format', 'summary']]]]],
        ], 'edges' => [['source' => 'start', 'target' => 'model'], ['source' => 'model', 'target' => 'format'], ['source' => 'format', 'target' => 'end']]]],
    ];
    $this->actingAs(User::factory()->create())->post(route('flows.import.store'), [
        'file' => UploadedFile::fake()->createWithContent('summary.yml', Yaml::dump($export, 10)),
    ])->assertSessionHasNoErrors();
    $nodes = app(WorkflowPublications::class)->editing(Flow::sole())['nodes'];
    expect($nodes['step-2']['_process_options'])->toMatchArray(['prompt' => 'Topic: {{var1}}', 'system_prompt' => 'Be concise'])
        ->and($nodes['step-2']['_mapping'])->toBe(['step-1.topic' => 'var1'])
        ->and($nodes['step-3']['_process_options']['code'])->toEndWith('return main(**input)')
        ->and($nodes['step-3']['_mapping'])->toBe(['step-2.ai_response' => ['text']])
        ->and($nodes['step-4']['_mapping'])->toBe(['step-3.result.summary' => ['summary']]);
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => []])->assertUnprocessable()->assertJsonValidationErrors('flow_data');
});

test('unsupported steps and unbound requests stay editable and require review before preview or publication', function () {
    $export = ['nodes' => [
        ['name' => 'HTTP', 'type' => 'n8n-nodes-base.httpRequest', 'parameters' => ['method' => 'POST', 'url' => 'https://example.test/orders',
            'authentication' => 'genericCredentialType', 'headerParameters' => [['value' => 'private-string']]], 'credentials' => ['id' => 'private-connection']],
        ['name' => 'Дальше', 'type' => 'community.custom', 'parameters' => ['private' => 'private-string']],
    ], 'connections' => ['HTTP' => ['main' => [[['type' => 'main', 'index' => 0, 'node' => 'Дальше']]]]]];
    $this->actingAs(User::factory()->create())->post(route('flows.import.store'), ['file' => UploadedFile::fake()->createWithContent('example.json', json_encode($export))])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $nodes = app(WorkflowPublications::class)->editing($flow)['nodes'];
    expect($nodes['step-1']['_process_options'])->toBe(['method' => 'POST', 'url' => 'https://example.test/orders'])
        ->and($nodes['step-2']['subsystem'])->toBe('import-step')
        ->and(json_encode($nodes))->not->toContain('private-string', 'private-connection');
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => []])->assertUnprocessable();
    $save = ['flow_data' => json_encode($nodes), 'name' => 'Новый процесс'];
    $this->put(route('flows.update', $flow), $save + ['publication_action' => 'draft'])->assertSessionHasNoErrors();
    $this->putJson(route('flows.update', $flow), $save + ['publication_action' => 'publish'])->assertUnprocessable();
    expect($flow->fresh()->published_version)->toEqual(0);
});

test('rejects malformed or incompatible exports atomically', function (string $name, string $content) {
    $this->actingAs(User::factory()->create())->from(route('flows.import'))->post(route('flows.import.store'), [
        'file' => UploadedFile::fake()->createWithContent($name, $content),
    ])->assertRedirect(route('flows.import'))->assertSessionHasErrors();
    expect(Flow::count())->toBe(0);
})->with([
    'invalid JSON' => ['flow.json', '{"nodes":['],
    'invalid YAML' => ['flow.yml', "app: [\n"],
    'nonfinite number' => ['flow.json', '{"nodes":[{"name":"Start","type":"x","parameters":{"n":1e999}}],"connections":{}}'],
    'unknown file' => ['flow.txt', '{}'],
    'oversized file' => ['big.json', str_repeat(' ', 1048577)],
    'alias' => ['flow.yaml', "workflow: &w {}\napp: *w\n"],
    'dangling link' => ['x.json', '{"nodes":[{"name":"a","type":"x"}],"connections":{"a":{"main":[[{"type":"main","index":0,"node":"b"}]]}}}'],
    'cycle' => ['x.json', '{"nodes":[{"name":"a","type":"x"}],"connections":{"a":{"main":[[{"type":"main","index":0,"node":"a"}]]}}}'],
    'parallel targets' => ['x.json', '{"nodes":[{"name":"a","type":"x"}],"connections":{"a":{"main":[[{},{}]]}}}'],
    'duplicate names' => ['x.json', '{"nodes":[{"name":"a","type":"x"},{"name":"a","type":"x"}],"connections":{}}'],
    'multiple workflows' => ['x.json', '[{"nodes":[]},{"nodes":[]}]'],
]);
