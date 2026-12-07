<?php

use App\Models\User;
use App\Models\WorkflowTemplate;
use Database\Seeders\WorkflowTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\ProcessOptions;

uses(RefreshDatabase::class);

test('the create page lists installed templates and keeps the blank editor available', function () {
    $this->actingAs(User::factory()->create());
    $page = $this->get(route('flows.create'))->assertOk()->assertSee('Выбрать шаблон')->assertSee('Пустой процесс');
    expect(array_keys($page->viewData('initial')))->toBe(['start']);
    foreach (['orders', 'web-leads', 'payment-alerts', 'support'] as $id) {
        $page->assertSee(route('flows.create', ['template' => $id]));
    }
    $this->get(route('flows.create', ['template' => 'missing']))->assertNotFound();
    expect(Flow::count())->toBe(0);
});

test('each starter template produces its intended payload and route in preview', function (string $template, array $overrides, array $samples, string $path, mixed $expected) {
    $this->actingAs(User::factory()->create());
    $nodes = $this->get(route('flows.create', ['template' => $template]))->assertOk()->viewData('initial');
    $input = array_replace_recursive(json_decode($nodes['start']['_ui']['inputTemplate'], true), $overrides);
    $this->postJson(route('flows.preview'), ['nodes' => $nodes, 'input' => $input, 'samples' => $samples])
        ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath($path, $expected);
})->with([
    'priority order' => ['orders', [], [], 'output.queue', 'priority'],
    'ordinary order' => ['orders', ['order' => ['total' => 99]], [], 'output.queue', 'normal'],
    'website lead' => ['web-leads', [], ['create-lead' => ['response' => ['result' => 17]]], 'steps.2.input.fields.EMAIL.0', ['VALUE' => 'anna@example.com', 'VALUE_TYPE' => 'WORK']],
    'payment confirmed' => ['payment-alerts', [], ['notify' => ['telegram_response' => ['ok' => true]]], 'steps.2.input.params.text', ['order' => 'A-102', 'amount' => 2490, 'currency' => 'RUB']],
    'payment pending' => ['payment-alerts', ['payment' => ['status' => 'pending']], [], 'steps.1.next', null],
    'urgent support' => ['support', [], [], 'output.response_minutes', 30],
    'regular support' => ['support', ['ticket' => ['urgency' => 'normal']], [], 'output.response_minutes', 240],
]);

test('a process keeps its own settings when the catalog is edited and reseeded', function () {
    $admin = User::factory()->create();
    config(['workflows.template_admins' => [$admin->uuid]]);
    $this->actingAs($owner = User::factory()->create());
    $url = route('flows.create', ['template' => 'support']);
    $page = $this->get($url)->assertOk();
    $copy = $page->viewData('initial');
    $copy['urgent']['_process_options']['map']['response_minutes'] = 15;
    $payload = ['name' => 'Моя поддержка', 'flow_data' => json_encode($copy), 'is_active' => 1, 'is_default' => 0];
    $this->post(route('flows.store'), $payload + ['publication_action' => 'draft'])->assertSessionHasNoErrors();
    $flow = Flow::where('owner_id', $owner->uuid)->sole();
    $this->get(route('flows.edit', $flow))->assertOk()->assertDontSee('Выбрать шаблон')
        ->assertViewHas('initial', fn (array $nodes): bool => $nodes['urgent']['_process_options']['map']['response_minutes'] === 15);

    $this->actingAs($admin)->get(route('templates.index'))->assertOk()->assertSee(route('templates.edit', 'support'));
    $nodes = $this->get(route('templates.edit', 'support'))->assertOk()->assertSee('Сохранить шаблон')->assertDontSee('Сохранить черновик')->viewData('initial');
    expect($nodes['urgent']['_process_options']['map']['response_minutes'])->toBe(30);
    $nodes['urgent']['_process_options']['map']['response_minutes'] = 5;
    $update = ['name' => 'Дежурная служба', 'description' => 'Разбор заявок', 'is_default' => 1, 'is_active' => 0, 'flow_data' => json_encode($nodes), 'revision' => 0];
    $this->put(route('templates.update', 'support'), $update)->assertSessionHasNoErrors()->assertRedirect(route('templates.edit', 'support'));
    $this->put(route('templates.update', 'support'), $update)->assertConflict();
    $this->seed(WorkflowTemplateSeeder::class);

    $this->actingAs($owner)->put(route('flows.update', $flow), $payload + ['publication_action' => 'publish'])->assertSessionHasNoErrors();
    expect(ProcessOptions::findOrFail($flow->fresh()->data['urgent']['subsystem'])->options['map']['response_minutes'])->toBe(15);
    $this->postJson(route('flows.run', $flow), ['input' => ['ticket' => ['urgency' => 'high']]])->assertJsonPath('output.response_minutes', 15);
    $next = $this->get($url)->assertSee('Разбор заявок')->assertOk();
    expect($next->viewData('editing'))->toBe(['name' => 'Дежурная служба', 'is_active' => false, 'is_default' => true])
        ->and($next->viewData('initial')['urgent']['_process_options']['map']['response_minutes'])->toBe(5);
});

test('the shared catalog and its mutations require template administration permission', function () {
    $template = WorkflowTemplate::factory()->create();
    $this->get(route('templates.edit', $template))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('flows.index'))->assertDontSee(route('templates.index'));
    $this->get(route('templates.index'))->assertForbidden();
    $this->get(route('templates.edit', $template))->assertForbidden();
    $this->getJson(route('templates.catalog'))->assertForbidden();
    $this->put(route('templates.update', $template), [])->assertForbidden();

    $admin = User::factory()->create();
    config(['workflows.template_admins' => [$admin->uuid]]);
    $this->actingAs($admin)->get(route('flows.index'))->assertSee(route('templates.index'));
    $catalog = $this->getJson(route('templates.catalog'))->assertOk()->collect()->keyBy('id');
    expect($catalog['telegram-send']['options'])->not->toHaveKey('bot-token')
        ->and($catalog['send-data']['options'])->not->toHaveKey('connection_id');
    foreach ([
        ['start' => ['id' => 'start', 'subsystem' => 'start', 'next' => ['missing']]],
        ['send' => ['id' => 'send', 'subsystem' => 'send-data', '_process_options' => ['connection_id' => (string) Str::uuid()]]],
        ['send' => ['id' => 'send', 'subsystem' => 'telegram-send', '_process_options' => ['bot-token' => 'private']]],
    ] as $nodes) {
        $this->putJson(route('templates.update', $template), [
            'name' => 'Настройки', 'description' => 'Описание', 'is_active' => 1, 'is_default' => 0,
            'flow_data' => json_encode($nodes), 'revision' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('flow_data');
    }
    expect($template->fresh()->revision)->toBe(0);
});
