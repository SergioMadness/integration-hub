<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use professionalweb\IntegrationHub\IntegrationHubDB\Models\Flow;

uses(RefreshDatabase::class);

function publicationPayload(string $value): array
{
    $nodes = ['answer' => ['id' => 'answer', 'subsystem' => 'default-values', '_process_options' => ['map' => ['answer' => $value]]]];

    return ['name' => $value, 'is_active' => 1, 'is_default' => 0, 'flow_data' => json_encode($nodes, JSON_THROW_ON_ERROR)];
}

test('drafts remain private to the editor until publication and each live run records its version', function () {
    $this->actingAs(User::factory()->create());
    $first = publicationPayload('First');
    $second = publicationPayload('Second');
    $this->post(route('flows.store'), $first + ['publication_action' => 'draft'])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $edit = route('flows.update', $flow->id);
    $run = route('flows.run', $flow->id);
    expect((int) $flow->published_version)->toBe(0)->and((bool) $flow->is_active)->toBeFalse();
    $this->postJson($run, ['input' => []])->assertConflict();
    $this->get(route('flows.edit', $flow->id))->assertOk()->assertSee('Сохранить черновик')->assertSee('Опубликовать');
    $this->put($edit, $first + ['publication_action' => 'publish', 'editor_revision' => 1])->assertSessionHasNoErrors();
    $token = $this->postJson(route('flows.webhook-token', $flow->id))->json('token');
    $draft = array_merge($second, ['is_active' => 0, 'is_default' => 1]);
    $this->put($edit, $draft)->assertSessionHasNoErrors();
    expect($flow->fresh()->name)->toBe('First')->and((bool) $flow->fresh()->is_active)->toBeTrue()
        ->and((bool) $flow->fresh()->is_default)->toBeFalse();
    $this->get(route('flows.edit', $flow->id))->assertViewHas('editing', fn ($data) => $data['name'] === 'Second' && ! $data['is_active']);
    $this->postJson(route('flows.preview'), ['nodes' => json_decode($draft['flow_data'], true), 'input' => []])->assertJsonPath('output.answer', 'Second');
    $this->postJson(route('flows.webhook', $flow->id), ['event' => 1], ['Authorization' => 'Bearer '.$token])
        ->assertOk()->assertJsonPath('output.answer', 'First');
    $this->put($edit, $second + ['publication_action' => 'publish', 'editor_revision' => 3])->assertSessionHasNoErrors();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Second');
    $this->put($edit, publicationPayload('Unpublished'))->assertSessionHasNoErrors();
    $restore = route('flows.versions.restore', [$flow->id, 1]);
    $this->post($restore, ['editor_revision' => 4])->assertConflict();
    $this->post($restore, ['editor_revision' => 5])->assertRedirect(route('flows.versions', $flow->id));
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'First');
    $this->get(route('flows.versions', $flow->id))->assertOk()->assertSee('Версия 3')->assertSee('Восстановлена из версии 1');
    $this->get(route('flows.edit', $flow->id))->assertViewHas('editing', fn ($data) => $data['name'] === 'Unpublished');
    $history = $this->getJson(route('flows.runs', $flow->id))->assertOk()->collect();
    expect($history->pluck('flow_version')->sort()->values()->all())->toBe([1, 2, 3]);
    $this->put($edit, $second + ['publication_action' => 'publish', 'editor_revision' => 5])->assertConflict();
    $this->actingAs(User::factory()->create());
    $this->get(route('flows.versions', $flow->id))->assertNotFound();
    $this->post($restore, ['editor_revision' => 6])->assertNotFound();
});

test('opening publications is read only and replacing a draft needs confirmation for its exact revision', function () {
    $this->actingAs(User::factory()->create());
    $this->post(route('flows.store'), publicationPayload('Original') + [
        'publication_action' => 'publish', 'schedule_cron' => '0 9 * * *', 'schedule_timezone' => 'Europe/Moscow',
    ])->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $update = route('flows.update', $flow);
    $edit = route('flows.edit', $flow);
    $first = route('flows.edit', [$flow, 'version' => 1]);
    $live = route('flows.edit', [$flow, 'version' => 2]);
    $this->put($update, publicationPayload('Live') + ['publication_action' => 'publish'])->assertSessionHasNoErrors();
    $this->get($first)->assertOk()->assertDontSee('текущий черновик будет заменён');
    $this->put($update, publicationPayload('Draft'))->assertSessionHasNoErrors();
    $draft = $flow->refresh()->draft_definition;
    $this->get(route('flows.versions', $flow))->assertOk()->assertSee('Открыть черновик')
        ->assertSee($first)->assertSee($live)->assertSee('Опубликовать версию 1');
    $this->get($first)->assertOk()->assertSee('текущий черновик будет заменён')->assertDontSee('Открыт сохранённый черновик')
        ->assertSee('name="source_version" value="1"', false)->assertSee('name="replace_draft" value="0"', false)
        ->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Original'
            && $data['schedule_cron'] === '0 9 * * *' && $data['schedule_timezone'] === 'Europe/Moscow'
            && $data['nodes']['answer']['_process_options']['map']['answer'] === 'Original');
    $this->get($live)->assertOk()->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Live');
    $this->get($edit)->assertOk()->assertDontSee('name="replace_draft"', false)
        ->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Draft');

    $changed = publicationPayload('Edited') + ['source_version' => 1];
    $this->putJson($update, $changed + ['replace_draft' => 1])->assertUnprocessable()->assertJsonValidationErrors('editor_revision');
    foreach (['draft', 'publish'] as $action) {
        $this->putJson($update, $changed + ['publication_action' => $action, 'editor_revision' => 3])
            ->assertUnprocessable()->assertJsonValidationErrors('replace_draft');
    }
    expect($flow->refresh()->draft_definition)->toBe($draft)->and($flow->editor_revision)->toBe(3);
    $this->put($update, publicationPayload('Newer draft') + ['editor_revision' => 3])->assertSessionHasNoErrors();
    $this->put($update, $changed + ['editor_revision' => 3, 'replace_draft' => 1])->assertConflict();
    $this->get($edit)->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Newer draft');
    $this->put($update, $changed + ['editor_revision' => 4, 'replace_draft' => 1])->assertRedirect($edit);
    $this->get($edit)->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Edited');
    $this->get($first)->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Original');
    $this->postJson(route('flows.run', $flow), ['input' => []])->assertJsonPath('output.answer', 'Live');
    $this->assertDatabaseCount('workflow_versions', 2);
    $this->get($edit.'?version=0')->assertNotFound();
    $this->get($edit.'?version=3')->assertNotFound();
    $this->get($edit.'?version=x')->assertNotFound();
    $this->actingAs(User::factory()->create())->get($first)->assertNotFound();
});

test('the ten version limit includes one draft and pruning never reuses a number or affects another flow', function () {
    $this->actingAs(User::factory()->create());
    $publish = ['publication_action' => 'publish'];
    $this->post(route('flows.store'), publicationPayload('First') + $publish)->assertSessionHasNoErrors();
    $flow = Flow::sole();
    $this->post(route('flows.store'), publicationPayload('Other') + $publish)->assertSessionHasNoErrors();
    $update = route('flows.update', $flow);
    $versions = fn (): array => DB::table('workflow_versions')->where('flow_id', $flow->id)->orderBy('version')->pluck('version')->all();
    foreach (range(2, 11) as $number) {
        $this->put($update, publicationPayload("Version {$number}") + $publish)->assertSessionHasNoErrors();
    }
    expect($versions())->toBe(range(2, 11));
    $this->put($update, publicationPayload('Draft') + ['source_version' => 2, 'editor_revision' => 11])->assertSessionHasNoErrors();
    $this->put($update, publicationPayload('Updated draft'))->assertSessionHasNoErrors();
    expect($versions())->toBe(range(3, 11));
    $this->get(route('flows.edit', [$flow, 'version' => 2]))->assertNotFound();
    $this->put($update, publicationPayload('Missing') + ['source_version' => 2, 'editor_revision' => 13, 'replace_draft' => 1])->assertNotFound();
    $this->post(route('flows.versions.restore', [$flow, 2]), ['editor_revision' => 13])->assertNotFound();
    $this->post(route('flows.versions.restore', [$flow, 3]), ['editor_revision' => 13])->assertSessionHasNoErrors();
    expect($versions())->toBe(range(4, 12))->and($flow->refresh()->name)->toBe('Version 3');
    $this->get(route('flows.edit', $flow))->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Updated draft');
    $this->put($update, publicationPayload('Updated draft') + $publish)->assertSessionHasNoErrors();
    expect($versions())->toBe(range(4, 13))->and($flow->refresh()->draft_definition)->toBeNull();
    $this->assertDatabaseHas('workflow_versions', ['flow_id' => Flow::where('name', 'Other')->sole()->id, 'version' => 1]);
});

test('the retention migration trims existing histories and leaves saved drafts intact', function () {
    $this->actingAs(User::factory()->create());
    $migration = require database_path('migrations/2026_12_14_094740_limit_workflow_version_history.php');
    foreach (['Live', 'With draft'] as $name) {
        $this->post(route('flows.store'), publicationPayload($name) + ['publication_action' => 'publish'])->assertSessionHasNoErrors();
        $flow = Flow::where('name', $name)->sole();
        if ($name === 'With draft') {
            $this->put(route('flows.update', $flow), publicationPayload('Saved draft'))->assertSessionHasNoErrors();
        }
        $history = DB::table('workflow_versions')->where('flow_id', $flow->id);
        $first = (array) $history->first();
        $history->insert(array_map(fn (int $number): array => ['version' => $number] + $first, range(2, 12)));
        $flow->published_version = 12;
        $flow->save();
    }

    $migration->up();
    $migration->up();
    $versions = fn (Flow $flow): array => DB::table('workflow_versions')->where('flow_id', $flow->id)->orderBy('version')->pluck('version')->all();
    expect($versions(Flow::where('name', 'Live')->sole()))->toBe(range(3, 12))
        ->and($versions($flow))->toBe(range(4, 12));
    $this->get(route('flows.edit', $flow))->assertOk()->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Saved draft');
});

test('a linked call continues to use the original legacy flow until publication and can run it again after rollback', function () {
    $this->actingAs($owner = User::factory()->create());
    $first = publicationPayload('Legacy');
    $child = new Flow(['owner_id' => $owner->uuid, 'name' => 'Legacy', 'is_active' => true,
        'data' => json_decode($first['flow_data'], true)]);
    $child->incrementing = false;
    $child->save();
    $this->post(route('flows.store'), ['name' => 'Parent', 'is_active' => 1, 'flow_data' => json_encode([
        'call' => ['id' => 'call', 'subsystem' => 'run-workflow', '_process_options' => ['flow_id' => $child->id]],
    ])])->assertSessionHasNoErrors();
    $parent = Flow::where('name', 'Parent')->sole();
    $run = route('flows.run', $parent->id);
    $edit = route('flows.update', $child->id);
    $this->put($edit, publicationPayload('Changed'))->assertSessionHasNoErrors();
    $legacy = route('flows.edit', [$child, 'version' => 1]);
    $this->get(route('flows.versions', $child))->assertOk()->assertSee($legacy);
    $this->get($legacy)->assertOk()->assertViewHas('editing', fn (array $data): bool => $data['name'] === 'Legacy');
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Legacy');
    $this->put($edit, publicationPayload('Changed') + ['publication_action' => 'publish'])->assertSessionHasNoErrors();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Changed');
    $this->post(route('flows.versions.restore', [$child->id, 1]), ['editor_revision' => 2])->assertSessionHasNoErrors();
    $this->postJson($run, ['input' => []])->assertJsonPath('output.answer', 'Legacy');
    expect(DB::table('workflow_runs')->where('flow_id', $child->id)->orderBy('flow_version')->pluck('flow_version')->all())->toBe([1, 2, 3]);
});
