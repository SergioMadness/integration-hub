<?php

use App\Models\User;
use App\Models\WorkflowTemplate;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(LazilyRefreshDatabase::class);

test('the sign in and registration titles use the product name with Laravel defaults', function (): void {
    config(['app.name' => 'Laravel']);

    $this->get(route('login'))->assertOk()->assertSee('<title>Вход — Integration Hub</title>', false);
    $this->get(route('register'))->assertOk()->assertSee('<title>Регистрация — Integration Hub</title>', false);
});

test('panel pages identify the section and the configured application', function (string $route, string $title): void {
    $user = User::factory()->create();
    config([
        'app.name' => 'Мой Hub',
        'billing.admins' => [$user->uuid],
        'metrics.admins' => [$user->uuid],
        'workflows.access_admins' => [$user->uuid],
        'workflows.template_admins' => [$user->uuid],
    ]);

    $this->actingAs($user)->get(route($route))->assertOk()->assertSee("<title>{$title} — Мой Hub</title>", false);
})->with([
    ['home', 'Обзор процессов'],
    ['metrics.index', 'Мониторинг'],
    ['flows.index', 'Процессы'],
    ['flows.create', 'Новый процесс'],
    ['flows.import', 'Импорт процесса'],
    ['templates.index', 'Шаблоны процессов'],
    ['connections.index', 'Подключения'],
    ['connections.create', 'Новое подключение'],
    ['billing.index', 'Тариф и использование'],
    ['tariffs.index', 'Управление тарифами'],
    ['tariffs.create', 'Новый тариф'],
    ['integration-access.index', 'Доступ к внутренней сети'],
]);

test('the editor distinguishes an escaped template name from a new process based on it', function (): void {
    $user = User::factory()->create();
    config(['app.name' => 'Integration Hub', 'workflows.template_admins' => [$user->uuid]]);
    $template = WorkflowTemplate::factory()->create(['name' => 'CRM & <ERP>']);

    $this->actingAs($user)->get(route('templates.edit', $template))->assertOk()
        ->assertSee('<title>CRM &amp; &lt;ERP&gt; — Редактор шаблона — Integration Hub</title>', false);
    $this->get(route('flows.create', ['template' => $template->id]))->assertOk()
        ->assertSee('<title>CRM &amp; &lt;ERP&gt; — Новый процесс — Integration Hub</title>', false);
});

test('workflow titles follow the open draft or published version', function (): void {
    config(['app.name' => 'Integration Hub']);
    $this->actingAs(User::factory()->create());
    $nodes = ['start' => ['id' => 'start', 'subsystem' => 'start']];
    $data = ['flow_data' => json_encode($nodes, JSON_THROW_ON_ERROR)];
    $this->post(route('flows.store'), $data + ['name' => 'Заказы', 'publication_action' => 'publish'])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $this->put(route('flows.update', $flow), $data + ['name' => 'Новые заказы', 'publication_action' => 'draft'])->assertSessionHasNoErrors();

    $this->get(route('flows.edit', $flow))->assertOk()
        ->assertSee('<title>Новые заказы — Редактор процесса — Integration Hub</title>', false);
    $this->get(route('flows.edit', [$flow, 'version' => 1]))->assertOk()
        ->assertSee('<title>Заказы — Версия 1 — Integration Hub</title>', false);
    $this->get(route('flows.versions', $flow))->assertOk()
        ->assertSee('<title>Заказы — Версии процесса — Integration Hub</title>', false);
});
