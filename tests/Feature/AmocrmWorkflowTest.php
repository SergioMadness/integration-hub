<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use professionalweb\IntegrationHub\Connections\ExternalConnection;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->owner = User::factory()->create(['can_use_own_connections' => true]);
    $this->actingAs($this->owner);
    $this->settings = ['name' => 'Отдел продаж', 'kind' => 'amocrm', 'endpoint' => 'https://sales.amocrm.ru',
        'auth_mode' => 'bearer', 'password' => 'fixture-token'];
    $this->post(route('connections.store'), $this->settings)->assertSessionHasNoErrors();
    $this->connection = ExternalConnection::sole();
});

test('an owner can create a lead and contact then update the same lead and its stage', function () {
    $catalog = collect($this->getJson(route('api.subsystems.index'))->assertOk()->assertDontSee('fixture-token')->json())->keyBy('id');
    $options = ['connection_id' => $this->connection->id];
    $custom = [['field_id' => 15, 'values' => [['value' => 'order-29']]]];
    $nodes = [
        'create' => ['id' => 'create', 'subsystem' => 'amocrm-create-lead', 'next' => ['update'], '_process_options' => $options + ['pipeline_id' => '12']],
        'update' => ['id' => 'update', 'subsystem' => 'amocrm-update-lead', 'next' => ['move'], '_process_options' => $options,
            '_mapping' => ['create.lead_id' => 'lead_id', 'original.fields' => 'custom_fields_values']],
        'move' => ['id' => 'move', 'subsystem' => 'amocrm-change-stage', '_process_options' => $options + ['status_id' => '31']],
    ];
    foreach ($nodes as $node) {
        $block = $catalog[$node['subsystem']];
        expect($block['module']['name'])->toBe('amoCRM')
            ->and($block['options']['connection_id']['choices'][$this->connection->id])->toBe('Отдел продаж');
    }
    $this->post(route('flows.store'), ['name' => 'Продажа', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $input = ['name' => 'Заказ', 'price' => '0', 'contact_name' => 'Анна', 'contact_email' => 'anna@example.org', 'contact_phone' => '+79000000000', 'fields' => $custom];
    $url = $this->connection->endpoint.'/api/v4/leads';
    Http::fake([
        $url.'/complex' => Http::response([['id' => 47, 'contact_id' => 12]]),
        $url => Http::sequence()->push(['_embedded' => ['leads' => [['id' => 47]]]])->push(['_embedded' => ['leads' => [['id' => 47]]]]),
    ]);
    $this->postJson(route('flows.run', Flow::sole()), ['input' => $input])->assertOk()
        ->assertJsonPath('status', 'success')->assertJsonPath('steps.0.output.contact_id', 12)->assertJsonPath('output.lead_id', 47);
    Http::assertSentCount(3);
    [$create, $update, $move] = Http::recorded()->map(fn ($pair): Request => $pair[0])->all();
    expect($create->url())->toBe($url.'/complex')->and($create->method())->toBe('POST')
        ->and($create->hasHeader('Authorization', 'Bearer fixture-token'))->toBeTrue()
        ->and($create->data())->toEqual([['name' => 'Заказ', 'price' => 0, 'pipeline_id' => 12, '_embedded' => ['contacts' => [[
            'name' => 'Анна', 'custom_fields_values' => [
                ['field_code' => 'EMAIL', 'values' => [['value' => 'anna@example.org', 'enum_code' => 'WORK']]],
                ['field_code' => 'PHONE', 'values' => [['value' => '+79000000000', 'enum_code' => 'WORK']]],
            ],
        ]]]]])
        ->and($update->method())->toBe('PATCH')->and($update->data())->toEqual([['id' => 47, 'custom_fields_values' => $custom]])
        ->and($move->method())->toBe('PATCH')->and($move->data())->toEqual([['id' => 47, 'status_id' => 31]]);
});

test('amoCRM requires the account endpoint, a token and an owned amoCRM connection', function () {
    $this->post(route('connections.store'), ['endpoint' => 'https://example.org'] + $this->settings)->assertSessionHasErrors('endpoint');
    $this->post(route('connections.store'), ['auth_mode' => 'none'] + $this->settings)->assertSessionHasErrors('auth_mode');
    $this->post(route('connections.store'), ['password' => null] + $this->settings)->assertSessionHasErrors('password');
    $this->post(route('connections.store'), ['kind' => 'http'] + $this->settings)->assertSessionHasNoErrors();
    $node = ['id' => 'create', 'subsystem' => 'amocrm-create-lead', '_process_options' => ['connection_id' => ExternalConnection::where('kind', 'http')->sole()->id]];
    $this->postJson(route('flows.preview'), ['nodes' => ['create' => $node], 'input' => []])->assertUnprocessable();
    $this->actingAs(User::factory()->create());
    $node['_process_options']['connection_id'] = $this->connection->id;
    $this->post(route('flows.store'), ['name' => 'Чужое подключение', 'is_active' => 1, 'flow_data' => json_encode(['create' => $node])])->assertSessionHasErrors('flow_data');
    Http::assertNothingSent();
});

test('invalid amoCRM inputs stop the step before sending a request', function (string $operation, array $input) {
    $node = ['id' => 'lead', 'subsystem' => $operation, '_process_options' => ['connection_id' => $this->connection->id]];
    $this->post(route('flows.store'), ['name' => 'Продажа', 'is_active' => 1, 'flow_data' => json_encode(['lead' => $node])])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::sole()), ['input' => $input])->assertOk()->assertJsonPath('status', 'failed');
    Http::assertNothingSent();
})->with([
    ['amocrm-create-lead', ['name' => 'Заказ']],
    ['amocrm-update-lead', ['lead_id' => 47]],
    ['amocrm-change-stage', ['lead_id' => 47]],
]);

test('amoCRM rejects an unconfirmed write without automatically resending it', function (int $status, array $body, string $error) {
    $node = ['id' => 'lead', 'subsystem' => 'amocrm-update-lead', '_process_options' => ['connection_id' => $this->connection->id]];
    $this->post(route('flows.store'), ['name' => 'Продажа', 'is_active' => 1, 'flow_data' => json_encode(['lead' => $node])])->assertSessionHasNoErrors();
    Http::fake(['https://sales.amocrm.ru/*' => Http::response($body, $status)]);
    $result = $this->postJson(route('flows.run', Flow::sole()), ['input' => ['lead_id' => 47, 'name' => 'Заказ']])->assertOk()->assertJsonPath('status', 'failed');
    expect($result->json('steps.0.error'))->toContain($error);
    Http::assertSentCount(1);
})->with([[401, [], 'HTTP 401'], [429, [], 'HTTP 429'], [200, ['_embedded' => ['leads' => [['id' => 99]]]], 'ID сделки']]);

test('a saved workflow manages a contact, links deals and starts CRM activities', function () {
    $base = 'https://sales.amocrm.ru/api/v4/';
    $options = ['connection_id' => $this->connection->id];
    $step = fn (string $id, string $operation, array $next, array $mapping, array $defaults = []) => [
        'id' => $id, 'subsystem' => 'amocrm-'.$operation, 'next' => $next,
        '_mapping' => $mapping, '_process_options' => $options + $defaults,
    ];
    $nodes = [
        'person' => $step('person', 'create-contact', ['edit'], ['original.name' => 'contact_name']),
        'edit' => $step('edit', 'update-contact', ['sale'], ['person.contact_id' => 'contact_id', 'original.phone' => 'contact_phone']),
        'sale' => $step('sale', 'create-lead', ['link'], ['edit.contact_id' => 'contact_id', 'original.order' => 'name']),
        'link' => $step('link', 'link-contact', ['task'], ['original.prior_sale' => 'lead_id', 'person.contact_id' => 'contact_id']),
        'task' => $step('task', 'create-task', ['note'], ['sale.lead_id' => 'entity_id'], ['text' => 'Перезвонить', 'due_in_minutes' => '60', 'responsible_user_id' => '72']),
        'note' => $step('note', 'add-note', ['bot'], ['person.contact_id' => 'contact_id', 'original.note' => 'text'], ['entity_type' => 'contacts']),
        'bot' => $step('bot', 'run-salesbot', [], ['sale.lead_id' => 'lead_id'], ['bot_id' => '32']),
    ];
    $this->freezeTime();
    Http::fake([
        $base.'contacts' => Http::sequence()
            ->push(['_embedded' => ['contacts' => [['id' => 17]]]])
            ->push(['_embedded' => ['contacts' => [['id' => 17]]]]),
        $base.'contacts/17' => Http::response(['id' => 17, 'custom_fields_values' => [['field_code' => 'PHONE', 'values' => [
            ['value' => '+79991111111', 'enum_code' => 'WORK'], ['value' => '+79992222222', 'enum_code' => 'HOME'],
        ]]]]),
        $base.'leads' => Http::response(['_embedded' => ['leads' => [['id' => 41]]]]),
        $base.'leads/43/link' => Http::response(['_embedded' => ['links' => [['to_entity_id' => 17, 'to_entity_type' => 'contacts']]]]),
        $base.'tasks' => Http::response(['_embedded' => ['tasks' => [['id' => 57]]]]),
        $base.'contacts/17/notes' => Http::response(['_embedded' => ['notes' => [['id' => 62, 'entity_id' => 17]]]]),
        $base.'bots/32/run' => Http::response('', 202),
    ]);
    $catalog = collect($this->getJson(route('api.subsystems.index'))->assertOk()->json())->keyBy('id');
    foreach ($nodes as $node) {
        expect($catalog[$node['subsystem']]['options']['connection_id']['choices'])->toHaveKey($this->connection->id);
    }
    $this->post(route('flows.store'), ['name' => 'CRM', 'is_active' => 1, 'flow_data' => json_encode($nodes)])->assertSessionHasNoErrors();
    $this->postJson(route('flows.run', Flow::sole()), ['input' => [
        'name' => 'Анна', 'phone' => '+79993333333', 'order' => 'Абонемент', 'prior_sale' => '43', 'note' => 'Доступ открыт',
    ]])->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('steps.3.output.lead_id', 43)
        ->assertJsonPath('steps.4.output.task_id', 57)->assertJsonPath('steps.5.output.note_id', 62)
        ->assertJsonPath('output.accepted', true)->assertJsonPath('output.bot_id', 32);
    $requests = Http::recorded()->map(fn ($pair) => $pair[0]);
    expect($requests->map(fn (Request $r) => $r->method())->all())->toBe(['POST', 'GET', 'PATCH', 'POST', 'POST', 'POST', 'POST', 'POST'])
        ->and($requests[0]->data())->toBe([['name' => 'Анна']])
        ->and($requests[2]->data()[0]['custom_fields_values'][0]['values'])->toBe([
            ['value' => '+79993333333', 'enum_code' => 'WORK'], ['value' => '+79992222222', 'enum_code' => 'HOME'],
        ])->and($requests[3]->data()[0]['_embedded']['contacts'])->toBe([['id' => 17]])
        ->and($requests[4]->data())->toBe([['to_entity_id' => 17, 'to_entity_type' => 'contacts']])
        ->and($requests[5]->data())->toEqual([['entity_type' => 'leads', 'entity_id' => 41, 'text' => 'Перезвонить', 'complete_till' => now()->addHour()->timestamp, 'responsible_user_id' => 72]])
        ->and($requests[6]->data())->toBe([['note_type' => 'common', 'params' => ['text' => 'Доступ открыт']]])
        ->and($requests[7]->data())->toEqual(['entity_id' => 41, 'entity_type' => 'leads']);
});

test('contact lookup checks exact normalized field values on every page and reports ambiguity', function () {
    $contact = fn (int $id, string $code, string $value) => ['id' => $id, 'custom_fields_values' => [[
        'field_code' => $code, 'values' => [['value' => $value]],
    ]]];
    $page = fn (array $contacts) => ['_embedded' => ['contacts' => $contacts]];
    $mail = $contact(31, 'EMAIL', 'Anna@example.org');
    $phone = $contact(31, 'PHONE', '+7 (900) 123-45-67');
    Http::fake(['https://sales.amocrm.ru/api/v4/contacts?*' => Http::sequence()
        ->push($page([$contact(5, 'EMAIL', 'joanna@example.org')]) + ['_links' => ['next' => ['href' => 'https://sales.amocrm.ru/api/v4/contacts?page=2']]])
        ->push($page([$mail]))->push($page([$phone]))
        ->push($page([$mail, $contact(22, 'EMAIL', 'anna@example.org')]))
        ->push(null, 204)]);
    $node = ['id' => 'lookup', 'subsystem' => 'amocrm-find-contact', '_process_options' => ['connection_id' => $this->connection->id]];
    $this->post(route('flows.store'), ['name' => 'Поиск', 'is_active' => 1, 'flow_data' => json_encode(['lookup' => $node])])->assertSessionHasNoErrors();
    $url = route('flows.run', Flow::sole());
    $this->postJson($url, ['input' => ['contact_email' => 'anna@example.org', 'contact_phone' => '+79001234567']])
        ->assertOk()->assertJsonPath('output.match_status', 'found')->assertJsonPath('output.contact_id', 31)->assertJsonPath('output.contact_ids', [31]);
    $this->postJson($url, ['input' => ['contact_email' => 'anna@example.org']])
        ->assertJsonPath('output.match_status', 'ambiguous')->assertJsonPath('output.contact_id', null)->assertJsonPath('output.contact_ids', [22, 31]);
    $this->postJson($url, ['input' => ['contact_phone' => '79001234560']])
        ->assertJsonPath('output.match_status', 'not_found')->assertJsonPath('output.contact_ids', []);
    Http::assertSent(fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), 'query=anna%40example.org') && str_contains($r->url(), 'page=2'));
    Http::assertSentCount(5);
});

test('the editor loads pipeline and stage names only through the owner connection', function () {
    $url = route('api.connections.pipelines', $this->connection);
    $this->actingAs(User::factory()->create())->getJson($url)->assertNotFound();
    Http::assertNothingSent();
    Http::fake(['https://sales.amocrm.ru/api/v4/leads/pipelines' => Http::response(['_embedded' => ['pipelines' => [
        ['id' => 17, 'name' => 'Продажи', '_embedded' => ['statuses' => [['id' => 42, 'name' => 'Оплачено', 'color' => '#fff']]]],
        ['id' => 18, 'name' => 'Архив', 'is_archive' => true],
    ]]])]);
    $this->actingAs($this->owner)->getJson($url)->assertOk()->assertExactJson([
        ['id' => 17, 'name' => 'Продажи', 'statuses' => [['id' => 42, 'name' => 'Оплачено']]],
    ]);
    Http::assertSentCount(1);
});

test('Salesbot blocks validate their target and only accept a queued response', function () {
    $node = ['id' => 'bot', 'subsystem' => 'amocrm-run-salesbot', '_process_options' => ['connection_id' => $this->connection->id, 'bot_id' => 10]];
    $this->post(route('flows.store'), ['name' => 'Бот', 'is_active' => 1, 'flow_data' => json_encode(['bot' => $node])])->assertSessionHasNoErrors();
    $url = route('flows.run', Flow::sole());
    $this->postJson($url, ['input' => ['entity_type' => 'companies', 'entity_id' => 1]])->assertJsonPath('status', 'failed');
    Http::assertNothingSent();
    Http::fake(['https://sales.amocrm.ru/api/v4/bots/10/run' => Http::response('', 200)]);
    $this->postJson($url, ['input' => ['entity_type' => 'contacts', 'entity_id' => 1]])->assertJsonPath('status', 'failed');
    Http::assertSentCount(1);
});
